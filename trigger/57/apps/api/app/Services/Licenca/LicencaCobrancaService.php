<?php

namespace App\Services\Licenca;

use App\Models\Empresa;
use App\Models\LicencaFatura;
use App\Models\LicencaFaturaItem;
use App\Models\LicencaVerba;
use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Cobranca\FakeInterCobrancaClient;
use App\Services\Cobranca\HttpLicencaInterCobrancaClient;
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
        private readonly AuditoriaService $auditoria,
    ) {}

    /**
     * Garante cobrança vigente (1ª ou renovação) — login + scheduler.
     * Emite na janela de alerta (LICENCA_ALERTA_DIAS antes do ciclo_fim) ou após o vencimento do ciclo.
     * Não reemite no meio do ciclo após pagamento (ADR-021).
     */
    public function garantirCobrancaInicial(?User $actor = null): ?LicencaFatura
    {
        if (! $this->acesso->enforceAtivo()) {
            return null;
        }

        $this->acesso->marcarPrimeiroLoginSePreciso();

        $aberta = LicencaFatura::query()
            ->where('status', LicencaFatura::STATUS_ABERTA)
            ->orderBy('vencimento')
            ->first();
        if ($aberta) {
            return $aberta;
        }

        if (! $this->deveAbrirCobrancaDoCiclo()) {
            return null;
        }

        return $this->emitirFatura(incluirVerbasPendentes: true, actor: $actor);
    }

    /**
     * Abre cobrança se não há ciclo (1ª vez) ou se já entrou na janela de aviso/após ciclo_fim.
     */
    public function deveAbrirCobrancaDoCiclo(): bool
    {
        $estado = $this->acesso->estado();
        $cicloFim = $estado->ciclo_fim;
        if ($cicloFim === null) {
            return true;
        }

        $hoje = now()->startOfDay();
        $inicioJanela = $cicloFim->copy()->startOfDay()->subDays($this->acesso->alertaDias());

        return $hoje->gte($inicioJanela);
    }

    /**
     * Categorias de verba (convenção na descrição — sem migration).
     *
     * @return list<string>
     */
    public static function categoriasVerba(): array
    {
        return ['NUVEM', 'CUSTOMIZACAO', 'SUSTENTACAO', 'IMPLEMENTACAO', 'OUTROS'];
    }

    /**
     * @return array{label: string, prefix: string}
     */
    public static function metaCategoriaVerba(string $categoria): array
    {
        return match (strtoupper($categoria)) {
            'NUVEM' => ['label' => 'Nuvem / uso', 'prefix' => 'Nuvem'],
            'CUSTOMIZACAO' => ['label' => 'Customização', 'prefix' => 'Customização'],
            'SUSTENTACAO' => ['label' => 'Sustentação', 'prefix' => 'Sustentação'],
            'IMPLEMENTACAO' => ['label' => 'Implementação', 'prefix' => 'Implementação'],
            default => ['label' => 'Outros', 'prefix' => ''],
        };
    }

    /**
     * Prévia da próxima fatura (sem gravar) — console dono.
     *
     * @return array{
     *   competencia: string,
     *   vencimento: string|null,
     *   total: string,
     *   itens: list<array{tipo: string, descricao: string, valor: string}>,
     *   inclui_implantacao: bool,
     *   verbas_qtde: int,
     *   fatura_aberta: array{id: int, codigo: string, total: string, vencimento: string|null}|null,
     *   cutoff: array{
     *     dias: int,
     *     prazo_ate: string|null,
     *     dentro_prazo: bool,
     *     aviso: bool,
     *     ciclo_inicio: string|null,
     *     ciclo_fim: string|null
     *   },
     *   beneficiario: array<string, string|null>
     * }
     */
    public function previaProximaFatura(bool $incluirVerbasPendentes = true): array
    {
        $montagem = $this->montarItensProximaFatura($incluirVerbasPendentes, lockVerbas: false);
        $estado = $this->acesso->estado();
        $vencimento = $estado->ciclo_fim
            ? $estado->ciclo_fim->toDateString()
            : now()->addMonth()->toDateString();

        $aberta = LicencaFatura::query()
            ->where('status', LicencaFatura::STATUS_ABERTA)
            ->orderBy('vencimento')
            ->first();

        return [
            'competencia' => now()->format('Y-m'),
            'vencimento' => $vencimento,
            'total' => number_format($montagem['total'], 2, '.', ''),
            'itens' => array_map(
                static fn (array $i) => [
                    'tipo' => $i['tipo'],
                    'descricao' => $i['descricao'],
                    'valor' => number_format((float) $i['valor'], 2, '.', ''),
                ],
                $montagem['itens']
            ),
            'inclui_implantacao' => $montagem['inclui_implantacao'],
            'verbas_qtde' => count($montagem['verbas']),
            'fatura_aberta' => $aberta ? [
                'id' => $aberta->id,
                'codigo' => $aberta->codigo,
                'total' => number_format((float) $aberta->total, 2, '.', ''),
                'vencimento' => $aberta->vencimento?->toDateString(),
            ] : null,
            'cutoff' => $this->cutoffVerbasDto(),
            'beneficiario' => $this->beneficiarioDto(),
        ];
    }

    /**
     * @return array{
     *   dias: int,
     *   prazo_ate: string|null,
     *   dentro_prazo: bool,
     *   aviso: bool,
     *   ciclo_inicio: string|null,
     *   ciclo_fim: string|null
     * }
     */
    public function cutoffVerbasDto(): array
    {
        $dias = max(0, (int) config('literp.licenca.verba_cutoff_dias', 3));
        $estado = $this->acesso->estado();
        $cicloFim = $estado->ciclo_fim;
        $prazoAte = null;
        $dentroPrazo = true;
        $aviso = false;

        if ($cicloFim) {
            $prazoAte = $cicloFim->copy()->subDays($dias)->startOfDay();
            $hoje = now()->startOfDay();
            $dentroPrazo = $hoje->lte($prazoAte);
            // Aviso nos últimos N dias do prazo OU após o prazo (ainda dá para lançar até emitir).
            $aviso = $hoje->gte($prazoAte->copy()->subDays(max(0, $dias))) && $hoje->lte($cicloFim->copy()->endOfDay());
            if ($hoje->gt($prazoAte)) {
                $aviso = true;
                $dentroPrazo = false;
            }
        }

        return [
            'dias' => $dias,
            'prazo_ate' => $prazoAte?->toDateString(),
            'dentro_prazo' => $dentroPrazo,
            'aviso' => $aviso,
            'ciclo_inicio' => $estado->ciclo_inicio?->toDateString(),
            'ciclo_fim' => $cicloFim?->toDateString(),
        ];
    }

    /**
     * @return array<string, string|null>
     */
    public function beneficiarioDto(): array
    {
        $b = config('literp.licenca.beneficiario', []);
        $cnpj = preg_replace('/\D/', '', (string) ($b['cnpj'] ?? '')) ?: '';
        $formatado = strlen($cnpj) === 14
            ? substr($cnpj, 0, 2).'.'.substr($cnpj, 2, 3).'.'.substr($cnpj, 5, 3).'/'
                .substr($cnpj, 8, 4).'-'.substr($cnpj, 12, 2)
            : ($cnpj !== '' ? $cnpj : null);

        return [
            'cnpj' => $cnpj !== '' ? $cnpj : null,
            'cnpj_formatado' => $formatado,
            'razao_social' => $b['razao_social'] ?? null,
            'nome_fantasia' => $b['nome_fantasia'] ?? null,
            'logradouro' => $b['logradouro'] ?? null,
            'numero' => $b['numero'] ?? null,
            'complemento' => $b['complemento'] ?? null,
            'bairro' => $b['bairro'] ?? null,
            'cidade' => $b['cidade'] ?? null,
            'uf' => $b['uf'] ?? null,
            'cep' => $b['cep'] ?? null,
        ];
    }

    /**
     * Emite fatura discriminada + Bolepix (fake ou Inter dono).
     */
    public function emitirFatura(bool $incluirVerbasPendentes = true, ?User $actor = null): LicencaFatura
    {
        return DB::transaction(function () use ($incluirVerbasPendentes, $actor) {
            $aberta = LicencaFatura::query()
                ->where('status', LicencaFatura::STATUS_ABERTA)
                ->lockForUpdate()
                ->orderBy('id')
                ->first();
            if ($aberta) {
                throw ValidationException::withMessages([
                    'fatura' => 'Já existe fatura aberta ('.$aberta->codigo
                        .'). Quite o pagamento, reemita o Pix ou atualize a fatura aberta com os lançamentos pendentes — não empilhar cobranças.',
                ]);
            }

            $montagem = $this->montarItensProximaFatura($incluirVerbasPendentes, lockVerbas: true);
            $itens = $montagem['itens'];
            $total = $montagem['total'];
            $incluiImplantacao = $montagem['inclui_implantacao'];
            $verbas = $montagem['verbas'];
            $cat = $montagem['catalogo'];

            if ($total <= 0) {
                throw ValidationException::withMessages([
                    'fatura' => 'Total da cobrança deve ser maior que zero.',
                ]);
            }

            $estado = $this->acesso->estado();
            $vencimento = $estado->ciclo_fim
                ? $estado->ciclo_fim->copy()->startOfDay()
                : now()->addMonth()->startOfDay();
            // Inter rejeita vencimento passado — ERP usa a data do ciclo; se já venceu, cobra com vencimento = hoje
            // e o gate já trata ciclo/fatura vencidos.
            if ($vencimento->lt(now()->startOfDay())) {
                $vencimento = now()->startOfDay();
            }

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

    public function emitirBolepix(LicencaFatura $fatura, ?string $idempotencyKey = null): LicencaFatura
    {
        $empresa = Empresa::query()->where('ativa', true)->orderBy('id')->first();
        $doc = preg_replace('/\D/', '', (string) ($empresa?->cnpj ?? '00000000000000')) ?: '00000000000000';
        $nome = (string) ($empresa?->razao_social ?: $empresa?->nome_fantasia ?: 'LITERP');

        $linhas = $fatura->itens()->orderBy('ordem')->get()
            ->map(fn ($i) => $i->descricao.': R$ '.number_format((float) $i->valor, 2, ',', '.'))
            ->implode(' | ');

        $client = $this->resolverClienteInter();
        $payload = [
            'seu_numero' => mb_substr(str_replace('-', '', $fatura->codigo), 0, 15),
            'valor' => number_format((float) $fatura->total, 2, '.', ''),
            'vencimento' => $fatura->vencimento->toDateString(),
            'pagador' => [
                'cpf_cnpj' => $doc,
                'nome' => mb_substr($nome, 0, 80),
                'email' => null,
                'endereco' => (string) ($empresa?->logradouro ?: 'Nao informado'),
                'numero' => (string) ($empresa?->numero ?: 'S/N'),
                'bairro' => (string) ($empresa?->bairro ?: 'Centro'),
                'cidade' => (string) ($empresa?->municipio ?: 'Belo Horizonte'),
                'uf' => (string) ($empresa?->uf ?: 'MG'),
                'cep' => (string) ($empresa?->cep ?: '30130000'),
            ],
            'mensagem' => mb_substr($fatura->codigo.' '.$linhas, 0, 80),
        ];
        if ($idempotencyKey !== null && $idempotencyKey !== '') {
            $payload['idempotency_key'] = $idempotencyKey;
        }
        $emitida = $client->emitirBolepix($payload);

        $fatura->forceFill([
            'inter_codigo_solicitacao' => $emitida['codigo_solicitacao'],
            'inter_txid' => $emitida['txid'] ?? null,
            'pix_copia_cola' => $emitida['pix_copia_cola'] ?? null,
            'linha_digitavel' => $emitida['linha_digitavel'] ?? null,
            'qr_url' => $emitida['qr_url'] ?? null,
            'pix_qr_base64' => $emitida['pix_qr_base64'] ?? null,
            'emitida_em' => now(),
            'payload_json' => $emitida['raw'] ?? $emitida,
        ])->save();

        return $fatura->fresh(['itens']) ?? $fatura;
    }

    /**
     * Substitui Bolepix da fatura aberta (ex.: trocar ensaio fake por Inter oficial).
     */
    public function reemitirBolepix(LicencaFatura $fatura, ?User $actor = null): LicencaFatura
    {
        if ($fatura->status !== LicencaFatura::STATUS_ABERTA) {
            throw ValidationException::withMessages([
                'fatura' => 'Só é possível reemitir Pix de fatura em aberto.',
            ]);
        }

        $antes = (string) ($fatura->inter_codigo_solicitacao ?? '');
        // Cancela a anterior na Inter (quando oficial) antes de emitir substituta.
        if ($antes !== '' && $this->driverEfetivo() !== 'fake'
            && ! str_starts_with(strtoupper($antes), 'FAKE-')) {
            try {
                app(HttpLicencaInterCobrancaClient::class)->cancelar($antes, 'SUBSTITUICAO');
            } catch (\Throwable) {
                // Não bloqueia reemissão — Inter pode já ter cancelado/expirado.
            }
        }
        // Nova chave: força Bolepix novo no Inter (não reaproveita idempotency da emissão anterior).
        $fatura = $this->emitirBolepix(
            $fatura,
            'reemit|'.$fatura->id.'|'.$antes.'|'.now()->format('YmdHis'),
        );

        $this->auditoria->registrar(
            'licenca.bolepix_reemitido',
            $actor,
            alvoTipo: 'licenca_fatura',
            alvoId: $fatura->id,
            meta: [
                'codigo' => $fatura->codigo,
                'inter_anterior' => $antes !== '' ? $antes : null,
                'inter_novo' => $fatura->inter_codigo_solicitacao,
                'driver' => $this->driverEfetivo(),
            ],
        );

        return $fatura;
    }

    /**
     * Inclui lançamentos pendentes na fatura já aberta e substitui o Bolepix.
     * Preserva código, competência, vencimento e ciclo. Não empilha fatura nova.
     */
    public function recomporFaturaAberta(LicencaFatura $fatura, ?User $actor = null): LicencaFatura
    {
        $fatura = $fatura->fresh(['itens']) ?? $fatura;
        if ($fatura->status !== LicencaFatura::STATUS_ABERTA) {
            throw ValidationException::withMessages([
                'fatura' => 'Só é possível atualizar fatura em aberto.',
            ]);
        }

        $this->sincronizar($fatura);
        $fatura = $fatura->fresh(['itens']) ?? $fatura;
        if ($fatura->status !== LicencaFatura::STATUS_ABERTA) {
            throw ValidationException::withMessages([
                'fatura' => 'A fatura '.$fatura->codigo.' já foi quitada. Não recompõe cobrança paga.',
            ]);
        }

        $codigoAntes = (string) ($fatura->inter_codigo_solicitacao ?? '');
        $totalAntes = number_format((float) $fatura->total, 2, '.', '');
        $faturaId = (int) $fatura->id;

        try {
            $preparada = DB::transaction(function () use ($faturaId, $codigoAntes) {
                $fatura = LicencaFatura::query()
                    ->whereKey($faturaId)
                    ->lockForUpdate()
                    ->firstOrFail();
                if ($fatura->status !== LicencaFatura::STATUS_ABERTA) {
                    throw ValidationException::withMessages([
                        'fatura' => 'Só é possível atualizar fatura em aberto.',
                    ]);
                }
                $fatura->load('itens');

                $montagem = $this->montarItensFaturaAberta($fatura);
                if ($montagem['verbas_novas']->isEmpty()) {
                    throw ValidationException::withMessages([
                        'fatura' => 'Não há lançamento pendente para incluir nesta fatura.',
                    ]);
                }
                if ($montagem['total'] <= 0) {
                    throw ValidationException::withMessages([
                        'fatura' => 'Total da cobrança deve ser maior que zero.',
                    ]);
                }

                $this->substituirCobrancaOficialAntesDeRecompor($fatura, $codigoAntes);

                $fatura->itens()->delete();
                foreach ($montagem['itens'] as $item) {
                    LicencaFaturaItem::query()->create([
                        'licenca_fatura_id' => $fatura->id,
                        'tipo' => $item['tipo'],
                        'descricao' => $item['descricao'],
                        'valor' => number_format((float) $item['valor'], 2, '.', ''),
                        'ordem' => $item['ordem'],
                    ]);
                }

                foreach ($montagem['verbas_novas'] as $v) {
                    $v->forceFill([
                        'pendente' => false,
                        'incluida_em_fatura_id' => $fatura->id,
                    ])->save();
                }

                $fatura->forceFill([
                    'total' => number_format($montagem['total'], 2, '.', ''),
                    'inclui_implantacao' => $montagem['inclui_implantacao'],
                ])->save();

                return [
                    'fatura' => $fatura->fresh(['itens']) ?? $fatura,
                    'itens' => count($montagem['itens']),
                    'verbas' => $montagem['verbas_novas']->count(),
                ];
            });
        } catch (ValidationException $e) {
            $atual = LicencaFatura::query()->find($faturaId);
            if ($atual && $atual->status === LicencaFatura::STATUS_ABERTA) {
                try {
                    $this->sincronizar($atual);
                } catch (\Throwable) {
                    // Consulta Inter indisponível: mantém o erro original da recomposição.
                }
            }
            throw $e;
        }

        $fatura = $preparada['fatura'];
        try {
            $fatura = $this->emitirBolepix(
                $fatura,
                'recomp|'.$fatura->id.'|'.$codigoAntes.'|'.now()->format('YmdHis'),
            );
        } catch (\Throwable $e) {
            throw ValidationException::withMessages([
                'fatura' => 'Fatura '.$fatura->codigo.' atualizada para R$ '
                    .number_format((float) $fatura->total, 2, ',', '.')
                    .', mas o novo Pix não foi emitido. Use Reemitir Pix. '
                    .($e instanceof ValidationException
                        ? (string) collect($e->errors())->flatten()->first()
                        : 'Falha na emissão.'),
            ]);
        }

        $this->auditoria->registrar(
            'licenca.fatura_recomposta',
            $actor,
            alvoTipo: 'licenca_fatura',
            alvoId: $fatura->id,
            meta: [
                'codigo' => $fatura->codigo,
                'total_anterior' => $totalAntes,
                'total' => (string) $fatura->total,
                'itens' => $preparada['itens'],
                'verbas' => $preparada['verbas'],
                'inter_anterior' => $codigoAntes !== '' ? $codigoAntes : null,
                'inter_novo' => $fatura->inter_codigo_solicitacao,
                'vencimento' => $fatura->vencimento?->toDateString(),
                'driver' => $this->driverEfetivo(),
            ],
        );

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

        $driver = $this->driverEfetivo();
        if ($pago && $driver !== 'fake') {
            // Fail-closed: webhook só libera após consulta Inter (dono).
            try {
                $consulta = $this->resolverClienteInter()->consultar($codigo);
                if (empty($consulta['pago'])) {
                    return ['ok' => true, 'fatura_id' => $fatura->id, 'status' => $fatura->status];
                }
                $this->marcarPaga($fatura, array_merge($payload, ['consulta' => $consulta['raw'] ?? $consulta]));
            } catch (\Throwable) {
                return ['ok' => false, 'motivo' => 'consulta_inter_indisponivel', 'fatura_id' => $fatura->id];
            }

            return ['ok' => true, 'fatura_id' => $fatura->id, 'status' => LicencaFatura::STATUS_PAGA];
        }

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

        // Não consulta Inter com código de ensaio FAKE-* após virada para production.
        $codigo = (string) $fatura->inter_codigo_solicitacao;
        if ($this->driverEfetivo() !== 'fake' && str_starts_with(strtoupper($codigo), 'FAKE-')) {
            return $fatura;
        }

        $client = $this->resolverClienteInter();
        $consulta = $client->consultar($codigo);
        if (! empty($consulta['pago'])) {
            return $this->marcarPaga($fatura, $consulta['raw'] ?? $consulta);
        }

        // Atualiza Pix/QR se a Inter já tiver detalhe e o local estiver vazio/desatualizado.
        $raw = is_array($consulta['raw'] ?? null) ? $consulta['raw'] : [];
        $pix = (string) (data_get($raw, 'pix.pixCopiaECola')
            ?? data_get($raw, 'pixCopiaECola')
            ?? '');
        if ($pix !== '' && $pix !== (string) $fatura->pix_copia_cola) {
            $fatura->forceFill([
                'pix_copia_cola' => $pix,
                'linha_digitavel' => data_get($raw, 'boleto.linhaDigitavel')
                    ?? data_get($raw, 'linhaDigitavel')
                    ?? $fatura->linha_digitavel,
                'pix_qr_base64' => data_get($raw, 'pix.qrCode')
                    ?? data_get($raw, 'pix.imagemQrcode')
                    ?? $fatura->pix_qr_base64,
            ])->save();
        }

        return $fatura->fresh(['itens']) ?? $fatura;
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
     * @param  array{descricao: string, valor: mixed, categoria?: string|null}  $data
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

        $categoria = strtoupper(trim((string) ($data['categoria'] ?? 'OUTROS')));
        if (! in_array($categoria, self::categoriasVerba(), true)) {
            throw ValidationException::withMessages([
                'categoria' => 'Categoria inválida.',
            ]);
        }

        $meta = self::metaCategoriaVerba($categoria);
        if ($meta['prefix'] !== '' && ! str_starts_with($desc, $meta['prefix'].' · ')) {
            $desc = $meta['prefix'].' · '.$desc;
        }

        return LicencaVerba::query()->create([
            'descricao' => mb_substr($desc, 0, 255),
            'valor' => number_format($valor, 2, '.', ''),
            'pendente' => true,
            'criado_por_user_id' => $actor?->id,
        ]);
    }

    public function removerVerbaPendente(int $id, ?User $actor = null): void
    {
        DB::transaction(function () use ($id, $actor) {
            $verba = LicencaVerba::query()->whereKey($id)->lockForUpdate()->first();
            if (! $verba) {
                throw ValidationException::withMessages([
                    'verba' => 'Verba não encontrada.',
                ]);
            }
            if (! $verba->pendente || $verba->incluida_em_fatura_id) {
                throw ValidationException::withMessages([
                    'verba' => 'Só é possível remover verba ainda pendente (não incluída em fatura).',
                ]);
            }

            $meta = ['descricao' => $verba->descricao, 'valor' => (string) $verba->valor];
            $verba->delete();

            $this->auditoria->registrar(
                'plataforma.billing_verba_removida',
                $actor,
                alvoTipo: 'licenca_verba',
                alvoId: $id,
                before: $meta,
            );
        });
    }

    /**
     * Discriminação da fatura aberta após incluir lançamentos pendentes.
     * Preserva implantação já cobrada nesta fatura e verbas já vinculadas a ela.
     *
     * @return array{
     *   itens: list<array{tipo: string, descricao: string, valor: float, ordem: int}>,
     *   total: float,
     *   inclui_implantacao: bool,
     *   verbas_novas: \Illuminate\Support\Collection<int, LicencaVerba>
     * }
     */
    private function montarItensFaturaAberta(LicencaFatura $fatura): array
    {
        $cat = $this->catalogo->singleton();
        $itens = [];
        $ordem = 0;
        $total = 0.0;

        $mensalidadeExistente = $fatura->itens
            ->first(fn (LicencaFaturaItem $i) => $i->tipo === 'MENSALIDADE');
        $mens = $mensalidadeExistente
            ? (float) $mensalidadeExistente->valor
            : (float) $cat->valor_mensalidade;
        $descMens = $mensalidadeExistente
            ? (string) $mensalidadeExistente->descricao
            : (string) $cat->descricao_mensalidade;
        $itens[] = [
            'tipo' => 'MENSALIDADE',
            'descricao' => $descMens,
            'valor' => $mens,
            'ordem' => $ordem++,
        ];
        $total += $mens;

        $incluiImplantacao = (bool) $fatura->inclui_implantacao;
        if ($incluiImplantacao) {
            $impExistente = $fatura->itens
                ->first(fn (LicencaFaturaItem $i) => $i->tipo === 'IMPLANTACAO');
            $imp = $impExistente
                ? (float) $impExistente->valor
                : (float) $cat->valor_implantacao;
            $descImp = $impExistente
                ? (string) $impExistente->descricao
                : (string) $cat->descricao_implantacao;
            if ($imp > 0) {
                $itens[] = [
                    'tipo' => 'IMPLANTACAO',
                    'descricao' => $descImp,
                    'valor' => $imp,
                    'ordem' => $ordem++,
                ];
                $total += $imp;
            }
        }

        $verbasJa = LicencaVerba::query()
            ->where('incluida_em_fatura_id', $fatura->id)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();
        $verbasNovas = LicencaVerba::query()
            ->where('pendente', true)
            ->orderBy('id')
            ->lockForUpdate()
            ->get();

        foreach ($verbasJa->concat($verbasNovas) as $v) {
            $val = (float) $v->valor;
            $itens[] = [
                'tipo' => 'VERBA',
                'descricao' => (string) $v->descricao,
                'valor' => $val,
                'ordem' => $ordem++,
            ];
            $total += $val;
        }

        return [
            'itens' => $itens,
            'total' => $total,
            'inclui_implantacao' => $incluiImplantacao,
            'verbas_novas' => $verbasNovas,
        ];
    }

    /**
     * Cancela a cobrança oficial anterior e só segue se ela não puder mais ser paga.
     */
    private function substituirCobrancaOficialAntesDeRecompor(LicencaFatura $fatura, string $codigoAntes): void
    {
        if ($codigoAntes === ''
            || $this->driverEfetivo() === 'fake'
            || str_starts_with(strtoupper($codigoAntes), 'FAKE-')) {
            return;
        }

        $client = app(HttpLicencaInterCobrancaClient::class);
        $antes = $client->consultar($codigoAntes);
        if (! empty($antes['pago'])) {
            throw ValidationException::withMessages([
                'fatura' => 'A cobrança '.$fatura->codigo.' já foi paga no Inter. Não recompõe fatura quitada.',
            ]);
        }

        $client->cancelar($codigoAntes, 'SUBSTITUICAO');

        $depois = ['status' => '', 'pago' => false, 'raw' => []];
        for ($tentativa = 1; $tentativa <= 5; $tentativa++) {
            $depois = $client->consultar($codigoAntes);
            if (! empty($depois['pago'])) {
                throw ValidationException::withMessages([
                    'fatura' => 'A cobrança '.$fatura->codigo.' foi paga no Inter durante a atualização. Nenhuma nova cobrança foi emitida.',
                ]);
            }
            $situacao = strtoupper(trim((string) ($depois['status'] ?? '')));
            if (in_array($situacao, ['CANCELADO', 'CANCELADA', 'EXPIRADO', 'BAIXADO'], true)) {
                return;
            }
            usleep(800000);
        }

        $situacao = strtoupper(trim((string) ($depois['status'] ?? '')));
        throw ValidationException::withMessages([
            'fatura' => 'Não foi possível cancelar a cobrança anterior no Inter (situação '
                .($situacao !== '' ? $situacao : 'desconhecida')
                .'). A fatura permanece com o valor atual.',
        ]);
    }

    /**
     * Monta discriminação da próxima fatura (emitir ou prévia).
     *
     * @return array{
     *   itens: list<array{tipo: string, descricao: string, valor: float, ordem: int}>,
     *   total: float,
     *   inclui_implantacao: bool,
     *   verbas: \Illuminate\Support\Collection<int, LicencaVerba>,
     *   catalogo: \App\Models\LicencaCatalogo
     * }
     */
    private function montarItensProximaFatura(bool $incluirVerbasPendentes, bool $lockVerbas): array
    {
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

        $verbas = collect();
        if ($incluirVerbasPendentes) {
            $q = LicencaVerba::query()
                ->where('pendente', true)
                ->orderBy('id');
            if ($lockVerbas) {
                $q->lockForUpdate();
            }
            $verbas = $q->get();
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

        return [
            'itens' => $itens,
            'total' => $total,
            'inclui_implantacao' => $incluiImplantacao,
            'verbas' => $verbas,
            'catalogo' => $cat,
        ];
    }

    public function driverEfetivo(): string
    {
        $driver = strtolower(trim((string) config('literp.licenca.cobranca_driver', 'fake')));

        return in_array($driver, ['sandbox', 'production', 'fake'], true) ? $driver : 'fake';
    }

    /**
     * PDF oficial do Bolepix (Inter dono). Não altera dados da fatura.
     */
    public function baixarPdfBoleto(LicencaFatura $fatura): string
    {
        $codigo = (string) ($fatura->inter_codigo_solicitacao ?? '');
        if ($codigo === '' || str_starts_with(strtoupper($codigo), 'FAKE-')) {
            throw ValidationException::withMessages([
                'fatura' => 'Boleto PDF só disponível após emissão oficial no Inter.',
            ]);
        }
        if ($this->driverEfetivo() === 'fake') {
            throw ValidationException::withMessages([
                'fatura' => 'PDF indisponível com LICENCA_COBRANCA_DRIVER=fake.',
            ]);
        }

        return app(HttpLicencaInterCobrancaClient::class)->obterPdf($codigo);
    }

    private function resolverClienteInter(): InterCobrancaClient
    {
        if ($this->driverEfetivo() === 'fake') {
            return app(FakeInterCobrancaClient::class);
        }

        // sandbox|production → cofre licenca_integracao_inter (nunca o Inter de vendas).
        return app(HttpLicencaInterCobrancaClient::class);
    }
}
