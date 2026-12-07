<?php

namespace App\Services\Licenca;

use App\Models\Empresa;
use App\Models\LicencaFatura;
use App\Models\LicencaFaturaItem;
use App\Models\LicencaVerba;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Cobranca\FakeInterCobrancaClient;
use App\Services\Cobranca\InterCobrancaClient;
use App\Support\CodigoSequencia;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class LicencaCobrancaService
{
    public function __construct(
        private readonly LicencaCatalogoService $catalogo,
        private readonly LicencaAcessoService $acesso,
        private readonly LicencaInterIntegracaoService $interCred,
        private readonly InterCobrancaClient $interVendas,
        private readonly AuditoriaService $auditoria,
    ) {}

    /**
     * Garante 1ª fatura no primeiro login (enforce) — mensalidade + implantação se pendente.
     */
    public function garantirCobrancaInicial(?User $actor = null): ?LicencaFatura
    {
        if (! $this->acesso->enforceAtivo()) {
            return null;
        }

        $this->acesso->marcarPrimeiroLoginSePreciso();

        $aberta = LicencaFatura::query()
            ->where('status', LicencaFatura::STATUS_ABERTA)
            ->exists();
        if ($aberta) {
            return LicencaFatura::query()
                ->where('status', LicencaFatura::STATUS_ABERTA)
                ->orderBy('vencimento')
                ->first();
        }

        $pagaNoCiclo = LicencaFatura::query()
            ->where('status', LicencaFatura::STATUS_PAGA)
            ->where('competencia', now()->format('Y-m'))
            ->exists();
        if ($pagaNoCiclo) {
            return null;
        }

        return $this->emitirFatura(incluirVerbasPendentes: true, actor: $actor);
    }

    /**
     * Emite fatura discriminada + Bolepix (fake ou Inter dono).
     */
    public function emitirFatura(bool $incluirVerbasPendentes = true, ?User $actor = null): LicencaFatura
    {
        return DB::transaction(function () use ($incluirVerbasPendentes, $actor) {
            $cat = $this->catalogo->singleton();
            $itens = [];
            $ordem = 0;
            $total = 0.0;

            $mens = (float) $cat->valor_mensalidade;
            $itens[] = [
                'tipo' => 'MENSALIDADE',
                'descricao' => (string) $cat->descricao_mensalidade,
                'valor' => $mens,
                'ordem' => $ordem++,
            ];
            $total += $mens;

            $incluiImplantacao = false;
            if (! $cat->implantacao_cobrada) {
                $imp = (float) $cat->valor_implantacao;
                if ($imp > 0) {
                    $itens[] = [
                        'tipo' => 'IMPLANTACAO',
                        'descricao' => (string) $cat->descricao_implantacao,
                        'valor' => $imp,
                        'ordem' => $ordem++,
                    ];
                    $total += $imp;
                    $incluiImplantacao = true;
                }
            }

            $verbas = [];
            if ($incluirVerbasPendentes) {
                $verbas = LicencaVerba::query()
                    ->where('pendente', true)
                    ->orderBy('id')
                    ->lockForUpdate()
                    ->get();
                foreach ($verbas as $v) {
                    $val = (float) $v->valor;
                    $itens[] = [
                        'tipo' => 'VERBA',
                        'descricao' => (string) $v->descricao,
                        'valor' => $val,
                        'ordem' => $ordem++,
                    ];
                    $total += $val;
                }
            }

            if ($total <= 0) {
                throw ValidationException::withMessages([
                    'fatura' => 'Total da cobrança deve ser maior que zero.',
                ]);
            }

            $estado = $this->acesso->estado();
            $vencimento = $estado->ciclo_fim
                ? $estado->ciclo_fim->copy()
                : now()->addMonth();

            $codigo = CodigoSequencia::next(
                'licenca_fatura',
                'LIC-',
                5,
                fn () => CodigoSequencia::maxSufixo('licenca_faturas'),
            );
            $fatura = LicencaFatura::query()->create([
                'codigo' => $codigo,
                'competencia' => now()->format('Y-m'),
                'vencimento' => $vencimento->toDateString(),
                'status' => LicencaFatura::STATUS_ABERTA,
                'total' => number_format($total, 2, '.', ''),
                'inclui_implantacao' => $incluiImplantacao,
                'criado_por_user_id' => $actor?->id,
            ]);

            foreach ($itens as $item) {
                LicencaFaturaItem::query()->create([
                    'licenca_fatura_id' => $fatura->id,
                    'tipo' => $item['tipo'],
                    'descricao' => $item['descricao'],
                    'valor' => number_format((float) $item['valor'], 2, '.', ''),
                    'ordem' => $item['ordem'],
                ]);
            }

            foreach ($verbas as $v) {
                $v->forceFill([
                    'pendente' => false,
                    'incluida_em_fatura_id' => $fatura->id,
                ])->save();
            }

            if ($incluiImplantacao) {
                $cat->forceFill(['implantacao_cobrada' => true])->save();
            }

            $this->emitirBolepix($fatura);

            $this->auditoria->registrar(
                'licenca.fatura_emitida',
                $actor,
                alvoTipo: 'licenca_fatura',
                alvoId: $fatura->id,
                meta: [
                    'codigo' => $fatura->codigo,
                    'total' => (string) $fatura->total,
                    'itens' => count($itens),
                ],
            );

            return $fatura->fresh(['itens']) ?? $fatura;
        });
    }

    public function emitirBolepix(LicencaFatura $fatura): LicencaFatura
    {
        $empresa = Empresa::query()->where('ativa', true)->orderBy('id')->first();
        $doc = preg_replace('/\D/', '', (string) ($empresa?->cnpj ?? '00000000000000')) ?: '00000000000000';
        $nome = (string) ($empresa?->razao_social ?: $empresa?->nome_fantasia ?: 'LITERP');

        $linhas = $fatura->itens()->orderBy('ordem')->get()
            ->map(fn ($i) => $i->descricao.': R$ '.number_format((float) $i->valor, 2, ',', '.'))
            ->implode(' | ');

        $client = $this->resolverClienteInter();
        $emitida = $client->emitirBolepix([
            'seu_numero' => mb_substr(str_replace('-', '', $fatura->codigo), 0, 15),
            'valor' => number_format((float) $fatura->total, 2, '.', ''),
            'vencimento' => $fatura->vencimento->toDateString(),
            'pagador' => [
                'cpf_cnpj' => $doc,
                'nome' => mb_substr($nome, 0, 80),
                'email' => null,
            ],
            'mensagem' => mb_substr($fatura->codigo.' '.$linhas, 0, 80),
        ]);

        $fatura->forceFill([
            'inter_codigo_solicitacao' => $emitida['codigo_solicitacao'],
            'inter_txid' => $emitida['txid'] ?? null,
            'pix_copia_cola' => $emitida['pix_copia_cola'] ?? null,
            'linha_digitavel' => $emitida['linha_digitavel'] ?? null,
            'qr_url' => $emitida['qr_url'] ?? null,
            'emitida_em' => now(),
            'payload_json' => $emitida['raw'] ?? $emitida,
        ])->save();

        return $fatura->fresh(['itens']) ?? $fatura;
    }

    public function marcarPaga(LicencaFatura $fatura, array $meta = []): LicencaFatura
    {
        if ($fatura->status === LicencaFatura::STATUS_PAGA) {
            return $fatura;
        }

        $fatura->forceFill([
            'status' => LicencaFatura::STATUS_PAGA,
            'paga_em' => now(),
            'payload_json' => array_merge($fatura->payload_json ?? [], ['pagamento' => $meta]),
        ])->save();

        $estado = $this->acesso->estado();
        $inicio = now()->toDateString();
        $fim = now()->addMonth()->toDateString();
        $estado->forceFill([
            'ciclo_inicio' => $inicio,
            'ciclo_fim' => $fim,
        ])->save();

        $this->auditoria->registrar(
            'licenca.fatura_paga',
            null,
            alvoTipo: 'licenca_fatura',
            alvoId: $fatura->id,
            meta: ['codigo' => $fatura->codigo],
        );

        return $fatura->fresh(['itens']) ?? $fatura;
    }

    /**
     * Webhook fan-out (após tentativa de venda).
     *
     * @return array{ok: bool, motivo?: string, fatura_id?: int, status?: string}
     */
    public function processarWebhook(array $payload): array
    {
        $codigo = (string) (
            $payload['codigoSolicitacao']
            ?? $payload['codigo_solicitacao']
            ?? data_get($payload, 'cobranca.codigoSolicitacao')
            ?? ''
        );
        if ($codigo === '') {
            return ['ok' => false, 'motivo' => 'codigoSolicitacao ausente'];
        }

        $fatura = LicencaFatura::query()
            ->where('inter_codigo_solicitacao', $codigo)
            ->lockForUpdate()
            ->first();

        if (! $fatura) {
            return ['ok' => false, 'motivo' => 'licenca_nao_encontrada'];
        }

        if ($fatura->status === LicencaFatura::STATUS_PAGA) {
            return ['ok' => true, 'fatura_id' => $fatura->id, 'status' => LicencaFatura::STATUS_PAGA];
        }

        $situacao = strtoupper(trim((string) (
            $payload['situacao']
            ?? data_get($payload, 'cobranca.situacao')
            ?? $payload['status']
            ?? ''
        )));
        $pago = in_array($situacao, ['RECEBIDO', 'PAGO', 'MARCADO_RECEBIDO', 'RECEBIDO_PIX'], true)
            || (bool) ($payload['pago'] ?? false);

        if (! $pago) {
            return ['ok' => true, 'fatura_id' => $fatura->id, 'status' => $fatura->status];
        }

        $this->marcarPaga($fatura, $payload);

        return ['ok' => true, 'fatura_id' => $fatura->id, 'status' => LicencaFatura::STATUS_PAGA];
    }

    public function sincronizar(LicencaFatura $fatura): LicencaFatura
    {
        if ($fatura->status !== LicencaFatura::STATUS_ABERTA || ! $fatura->inter_codigo_solicitacao) {
            return $fatura;
        }

        $client = $this->resolverClienteInter();
        $consulta = $client->consultar((string) $fatura->inter_codigo_solicitacao);
        if (! empty($consulta['pago'])) {
            return $this->marcarPaga($fatura, $consulta['raw'] ?? $consulta);
        }

        return $fatura;
    }

    public function simularPagamento(LicencaFatura $fatura): LicencaFatura
    {
        $driver = (string) config('literp.licenca.cobranca_driver', 'fake');
        $stage = strtolower((string) config('literp.stage', 'local'));
        if ($driver !== 'fake' || $stage === 'production') {
            throw ValidationException::withMessages([
                'fatura' => 'Simular pagamento só com LICENCA_COBRANCA_DRIVER=fake fora de production.',
            ]);
        }
        if (! $fatura->inter_codigo_solicitacao) {
            throw ValidationException::withMessages(['fatura' => 'Cobrança ainda sem código Inter.']);
        }

        $client = $this->resolverClienteInter();
        $res = $client->simularPagamento((string) $fatura->inter_codigo_solicitacao);
        if (! empty($res['pago'])) {
            return $this->marcarPaga($fatura, $res['raw'] ?? $res);
        }

        return $fatura;
    }

    /**
     * @param  array{descricao: string, valor: mixed}  $data
     */
    public function adicionarVerba(array $data, ?User $actor = null): LicencaVerba
    {
        $desc = trim((string) ($data['descricao'] ?? ''));
        $valor = (float) ($data['valor'] ?? 0);
        if ($desc === '' || $valor <= 0) {
            throw ValidationException::withMessages([
                'verba' => 'Informe descrição e valor maior que zero.',
            ]);
        }

        return LicencaVerba::query()->create([
            'descricao' => mb_substr($desc, 0, 255),
            'valor' => number_format($valor, 2, '.', ''),
            'pendente' => true,
            'criado_por_user_id' => $actor?->id,
        ]);
    }

    private function resolverClienteInter(): InterCobrancaClient
    {
        $driver = strtolower((string) config('literp.licenca.cobranca_driver', 'fake'));
        if ($driver === 'fake') {
            return app(FakeInterCobrancaClient::class);
        }

        // Sandbox/production: enquanto o HTTP dedicado do dono não estiver wired,
        // reusa a porta de vendas só se o driver fake não estiver ativo — lab usa fake.
        // Produção real deve configurar LICENCA_COBRANCA_DRIVER=fake até cert dono, ou sales client.
        return $this->interVendas;
    }
}
