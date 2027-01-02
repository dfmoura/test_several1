<?php

namespace App\Services\Checkout;

use App\Models\Venda;
use App\Services\Cobranca\InterCobrancaClient;
use App\Services\Integracao\IntegracaoCredencialService;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/**
 * Links públicos tokenizados (ADR-018) — frete (TERCEIROS) + cobrança Inter.
 */
final class CheckoutLinkService
{
    public const STATUS_DISPENSADA = 'DISPENSADA';

    public const STATUS_NENHUMA = 'NENHUMA';

    public const STATUS_PENDENTE = 'PENDENTE';

    public const STATUS_PAGA = 'PAGA';

    public const STATUS_EXPIRADA = 'EXPIRADA';

    public function __construct(
        private readonly InterCobrancaClient $inter,
        private readonly IntegracaoCredencialService $integracoes,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $opcoes
     * @return array{url: string, token: string, expira_em: string, opcoes_qtde: int}
     */
    public function gerarLinkFrete(Venda $venda, array $opcoes): array
    {
        if (($venda->tipo_entrega ?? Venda::ENTREGA_RETIRAR) !== Venda::ENTREGA_TERCEIROS) {
            throw ValidationException::withMessages([
                'frete' => 'Link de frete só para entrega Terceiros.',
            ]);
        }
        if (! in_array($venda->status, ['RASCUNHO', 'CONFIRMADA'], true)) {
            throw ValidationException::withMessages([
                'venda' => 'Venda não aceita escolha de frete neste status.',
            ]);
        }
        if ($opcoes === []) {
            throw ValidationException::withMessages([
                'frete' => 'Cotar frete antes de gerar o link.',
            ]);
        }

        $ttl = max(1, (int) config('literp.checkout.token_ttl_hours', 72));
        $token = $this->newToken();
        $expira = now()->addHours($ttl);

        $venda->checkout_frete_token = $token;
        $venda->checkout_frete_opcoes_json = array_values($opcoes);
        $venda->checkout_frete_expira_em = $expira;
        $venda->save();

        return [
            'url' => $this->publicUrl($token),
            'token' => $token,
            'expira_em' => $expira->toIso8601String(),
            'opcoes_qtde' => count($opcoes),
        ];
    }

    /**
     * @return array{url: string, token: string, expira_em: string, cobranca: array<string, mixed>}
     */
    public function emitirCobrancaELink(Venda $venda): array
    {
        // Lock por venda — evita Bolepix duplicado em clique duplo (P1).
        return DB::transaction(function () use ($venda) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();

            if (! in_array($venda->status, ['RASCUNHO', 'CONFIRMADA'], true)) {
                throw ValidationException::withMessages([
                    'venda' => 'Cobrança só em rascunho ou venda confirmada.',
                ]);
            }
            if (($venda->tipo_entrega ?? '') === Venda::ENTREGA_TERCEIROS && ! $venda->temFreteTerceiros()) {
                throw ValidationException::withMessages([
                    'frete' => 'Escolha o frete antes da cobrança.',
                ]);
            }
            if (bccomp((string) $venda->total, '0', 2) <= 0) {
                throw ValidationException::withMessages([
                    'cobranca' => 'Total da venda deve ser maior que zero.',
                ]);
            }

            if ($venda->cobranca_status === self::STATUS_PAGA) {
                return $this->linkCobrancaOut($venda);
            }
            if ($venda->recebimentos()->exists()) {
                throw ValidationException::withMessages([
                    'cobranca' => 'Esta venda já tem recebimento do extrato. Remova o recebimento antes de emitir cobrança.',
                ]);
            }

            if ($venda->cobranca_status === self::STATUS_PENDENTE
                && $venda->cobranca_codigo_solicitacao
                && $venda->checkout_cobranca_token) {
                return $this->linkCobrancaOut($venda);
            }

            $venda->loadMissing('cliente');
            $cliente = $venda->cliente;
            if (! $cliente) {
                throw ValidationException::withMessages(['cliente' => 'Cliente obrigatório.']);
            }

            $emitida = $this->inter->emitirBolepix([
                'seu_numero' => mb_substr($venda->codigo, 0, 15),
                'valor' => number_format((float) $venda->total, 2, '.', ''),
                'vencimento' => Carbon::now()->addDays(3)->toDateString(),
                'pagador' => [
                    'cpf_cnpj' => (string) $cliente->documento,
                    'nome' => (string) $cliente->nome,
                    'email' => $cliente->email ?? null,
                    'endereco' => (string) ($cliente->logradouro ?? ''),
                    'numero' => (string) ($cliente->numero ?? ''),
                    'bairro' => (string) ($cliente->bairro ?? ''),
                    'cidade' => (string) ($cliente->municipio ?? ''),
                    'uf' => (string) ($cliente->uf ?? ''),
                    'cep' => (string) ($cliente->cep ?? ''),
                ],
                'mensagem' => 'Venda '.$venda->codigo,
            ]);

            $ttl = max(1, (int) config('literp.checkout.token_ttl_hours', 72));
            $token = $this->newToken();
            $expira = now()->addHours($ttl);

            $venda->cobranca_status = self::STATUS_PENDENTE;
            $venda->cobranca_codigo_solicitacao = $emitida['codigo_solicitacao'];
            $venda->cobranca_txid = $emitida['txid'];
            $venda->cobranca_valor = number_format((float) $venda->total, 2, '.', '');
            $venda->cobranca_pix_copia_cola = $emitida['pix_copia_cola'];
            $venda->cobranca_linha_digitavel = $emitida['linha_digitavel'];
            $venda->cobranca_qr_url = $emitida['qr_url'];
            $venda->cobranca_emitida_em = now();
            $venda->cobranca_payload_json = $emitida['raw'];
            $venda->checkout_cobranca_token = $token;
            $venda->checkout_cobranca_expira_em = $expira;
            $venda->save();

            return $this->linkCobrancaOut($venda);
        });
    }

    /**
     * @return array<string, mixed>
     */
    public function resolverPublico(string $token): array
    {
        $venda = $this->findByToken($token);
        $modo = $this->modoDoToken($venda, $token);
        $this->assertTokenValido($venda, $token, $modo);

        $out = [
            'token' => $token,
            'modo' => $modo,
            'venda' => [
                'codigo' => $venda->codigo,
                'status' => $venda->status,
                'tipo_entrega' => $venda->tipo_entrega ?: Venda::ENTREGA_RETIRAR,
                'total' => (string) $venda->total,
                'frete_valor' => number_format((float) ($venda->frete_valor ?? 0), 2, '.', ''),
                'frete_servico_nome' => $venda->frete_servico_nome,
                'frete_transportadora' => $venda->frete_transportadora,
            ],
            'cliente' => [
                'nome' => $venda->cliente?->nome,
            ],
            'entrega' => $this->resumoEntregaPublico($venda),
            'cobranca' => null,
            'frete_opcoes' => [],
            'pode_simular_pagamento' => $this->integracoes->driverCobranca() === 'fake',
            'pode_emitir_cobranca' => $this->podeEmitirCobranca($venda),
        ];

        if ($modo === 'frete' || ($modo === 'cobranca' && ($venda->tipo_entrega ?? '') === Venda::ENTREGA_TERCEIROS && ! $venda->temFreteTerceiros())) {
            $out['frete_opcoes'] = is_array($venda->checkout_frete_opcoes_json)
                ? $venda->checkout_frete_opcoes_json
                : [];
        }

        if (in_array($venda->cobranca_status, [self::STATUS_PENDENTE, self::STATUS_PAGA], true)) {
            $out['cobranca'] = [
                'status' => $venda->cobranca_status,
                'valor' => $venda->cobranca_valor !== null
                    ? number_format((float) $venda->cobranca_valor, 2, '.', '')
                    : (string) $venda->total,
                'pix_copia_cola' => $venda->cobranca_pix_copia_cola,
                'linha_digitavel' => $venda->cobranca_linha_digitavel,
                'qr_url' => $venda->cobranca_qr_url,
                'paga_em' => $venda->cobranca_paga_em?->toIso8601String(),
            ];
            $out['pode_emitir_cobranca'] = false;
        }

        return $out;
    }

    /** Só bairro, cidade e UF: o link público não expõe o endereço completo (ADR-024). */
    private function resumoEntregaPublico(Venda $venda): ?string
    {
        if (($venda->tipo_entrega ?? '') !== Venda::ENTREGA_TERCEIROS) {
            return null;
        }
        $e = $venda->enderecoEntrega() ?? $venda->cliente?->only(['bairro', 'municipio', 'uf']) ?? [];
        $cidade = implode('/', array_filter([trim((string) ($e['municipio'] ?? '')), trim((string) ($e['uf'] ?? ''))]));
        $txt = implode(' · ', array_filter([trim((string) ($e['bairro'] ?? '')), $cidade]));

        return $txt !== '' ? $txt : null;
    }

    /**
     * Cliente no link de frete: gera Bolepix na sequência (mesmo token).
     *
     * @return array<string, mixed>
     */
    public function emitirCobrancaPublico(string $token): array
    {
        return DB::transaction(function () use ($token) {
            $venda = $this->findByToken($token, lock: true);
            // Aceita token de frete ou de cobrança (reabrir link).
            $modo = $this->modoDoToken($venda, $token);
            $this->assertTokenValido($venda, $token, $modo === 'cobranca' ? 'cobranca' : 'frete');
            $this->emitirCobrancaELink($venda);

            return $this->resolverPublico($token);
        });
    }

    public function podeEmitirCobranca(Venda $venda): bool
    {
        if (! in_array($venda->status, ['RASCUNHO', 'CONFIRMADA'], true)) {
            return false;
        }
        if (in_array($venda->cobranca_status, [self::STATUS_PENDENTE, self::STATUS_PAGA, self::STATUS_DISPENSADA], true)) {
            return false;
        }
        if (bccomp((string) $venda->total, '0', 2) <= 0) {
            return false;
        }
        if (($venda->tipo_entrega ?? Venda::ENTREGA_RETIRAR) === Venda::ENTREGA_TERCEIROS) {
            return $venda->temFreteTerceiros();
        }

        return true;
    }

    /**
     * Venda direta (sem Bolepix): marca DISPENSADA — Confirmar/FAT liberados (BL-038).
     * Não apaga PENDENTE/PAGA (evita abandonar cobrança Inter silenciosamente).
     */
    public function dispensarCobranca(Venda $venda): Venda
    {
        if (! in_array($venda->status, ['RASCUNHO', 'CONFIRMADA'], true)) {
            throw ValidationException::withMessages([
                'venda' => 'Só rascunho ou venda confirmada podem dispensar cobrança.',
            ]);
        }
        if ($venda->cobranca_status === self::STATUS_DISPENSADA) {
            return $venda;
        }
        if ($venda->cobranca_status === self::STATUS_PAGA) {
            throw ValidationException::withMessages([
                'cobranca' => 'Cobrança já está paga — não é possível dispensar.',
            ]);
        }
        if ($venda->cobranca_status === self::STATUS_PENDENTE) {
            throw ValidationException::withMessages([
                'cobranca' => 'Há Bolepix pendente. Aguarde PAGA ou cancele a venda antes de seguir sem cobrança.',
            ]);
        }

        $venda->cobranca_status = self::STATUS_DISPENSADA;
        $venda->save();

        return $venda->fresh() ?? $venda;
    }

    public function podeDispensarCobranca(Venda $venda): bool
    {
        if (! in_array($venda->status, ['RASCUNHO', 'CONFIRMADA'], true)) {
            return false;
        }

        return ! in_array(
            $venda->cobranca_status ?: 'NENHUMA',
            [self::STATUS_PENDENTE, self::STATUS_PAGA, self::STATUS_DISPENSADA],
            true
        );
    }

    /**
     * @param  array<string, mixed>  $opcao
     */
    public function escolherFretePublico(string $token, array $opcao): array
    {
        return DB::transaction(function () use ($token, $opcao) {
            $venda = $this->findByToken($token, lock: true);
            $this->assertTokenValido($venda, $token, 'frete');
            if ($venda->status !== 'RASCUNHO' && $venda->status !== 'CONFIRMADA') {
                throw ValidationException::withMessages(['venda' => 'Frete não pode mais ser alterado.']);
            }
            $cob = strtoupper((string) ($venda->cobranca_status ?: 'NENHUMA'));
            if (in_array($cob, [self::STATUS_PENDENTE, self::STATUS_PAGA], true)) {
                throw ValidationException::withMessages([
                    'cobranca' => 'Cobrança '.$cob.' — frete/total não podem mudar.',
                ]);
            }
            if (($venda->tipo_entrega ?? '') !== Venda::ENTREGA_TERCEIROS) {
                throw ValidationException::withMessages(['frete' => 'Venda não é Terceiros.']);
            }

            $servicoId = (int) ($opcao['servico_id'] ?? 0);
            $opcoes = is_array($venda->checkout_frete_opcoes_json) ? $venda->checkout_frete_opcoes_json : [];
            $escolhida = null;
            foreach ($opcoes as $o) {
                if ((int) ($o['servico_id'] ?? 0) === $servicoId) {
                    $escolhida = $o;
                    break;
                }
            }
            if ($escolhida === null) {
                throw ValidationException::withMessages(['frete' => 'Opção de frete inválida para este link.']);
            }

            $this->gravarFreteSnapshot($venda, $escolhida);

            return $this->resolverPublico($token);
        });
    }

    /**
     * @param  array<string, mixed>  $frete
     */
    private function gravarFreteSnapshot(Venda $venda, array $frete): void
    {
        $servicoId = (int) ($frete['servico_id'] ?? 0);
        $preco = (string) ($frete['preco'] ?? '0');
        if ($servicoId < 1 || bccomp($preco, '0', 2) <= 0) {
            throw ValidationException::withMessages(['frete' => 'Opção de frete inválida.']);
        }
        $caixa = is_array($frete['caixa'] ?? null) ? $frete['caixa'] : [];
        $venda->frete_origem = Venda::FRETE_SUPERFRETE;
        $venda->frete_valor = number_format((float) $preco, 2, '.', '');
        $venda->frete_servico_id = $servicoId;
        $venda->frete_servico_nome = isset($frete['servico_nome']) ? (string) $frete['servico_nome'] : null;
        $venda->frete_transportadora = isset($frete['transportadora']) ? (string) $frete['transportadora'] : null;
        $venda->frete_transportador_parceiro_id = null;
        $venda->frete_transportador_cnpj = null;
        $venda->frete_prazo_dias = isset($frete['prazo_dias']) ? max(0, (int) $frete['prazo_dias']) : null;
        $venda->frete_altura = isset($caixa['altura']) ? (float) $caixa['altura'] : null;
        $venda->frete_largura = isset($caixa['largura']) ? (float) $caixa['largura'] : null;
        $venda->frete_comprimento = isset($caixa['comprimento']) ? (float) $caixa['comprimento'] : null;
        $venda->frete_peso_kg = isset($caixa['peso_kg']) ? (float) $caixa['peso_kg'] : null;
        $venda->frete_cotacao_json = $frete;

        $venda->loadMissing('itens');
        $venda->total = $venda->totalComAjuste();
        $venda->save();
    }

    public function sincronizarPagamento(Venda $venda): Venda
    {
        if ($venda->cobranca_status === self::STATUS_PAGA) {
            return $venda;
        }
        if ($venda->cobranca_status !== self::STATUS_PENDENTE || ! $venda->cobranca_codigo_solicitacao) {
            throw ValidationException::withMessages([
                'cobranca' => 'Não há cobrança pendente para sincronizar.',
            ]);
        }

        $consulta = $this->inter->consultar((string) $venda->cobranca_codigo_solicitacao);
        if ($consulta['pago']) {
            $this->marcarPaga($venda, $consulta['raw']);
        }

        return $venda->fresh() ?? $venda;
    }

    public function simularPagamentoPublico(string $token): array
    {
        $stage = strtolower((string) config('literp.stage', 'local'));
        $driver = $this->integracoes->driverCobranca();
        // Lab: fake em local/homolog (SEFAZ homolog + Bolepix fake). Nunca em production nem com Inter real.
        if ($driver !== 'fake' || $stage === 'production') {
            throw ValidationException::withMessages([
                'cobranca' => 'Simular pagamento disponível só com driver fake (fora de production).',
            ]);
        }

        $venda = $this->findByToken($token, lock: true);
        $this->assertTokenValido($venda, $token, 'cobranca');
        if ($venda->cobranca_status === self::STATUS_PAGA) {
            return $this->resolverPublico($token);
        }
        if ($venda->cobranca_status !== self::STATUS_PENDENTE || ! $venda->cobranca_codigo_solicitacao) {
            throw ValidationException::withMessages(['cobranca' => 'Cobrança ainda não emitida.']);
        }

        $res = $this->inter->simularPagamento((string) $venda->cobranca_codigo_solicitacao);
        if ($res['pago']) {
            $this->marcarPaga($venda, $res['raw']);
        }

        return $this->resolverPublico($token);
    }

    /**
     * Pull público: consulta Inter e atualiza se pago.
     *
     * @return array<string, mixed>
     */
    public function sincronizarPagamentoPublico(string $token): array
    {
        return DB::transaction(function () use ($token) {
            $venda = $this->findByToken($token, lock: true);
            $this->assertTokenValido($venda, $token, 'cobranca');
            $this->sincronizarPagamento($venda);

            return $this->resolverPublico($token);
        });
    }

    /**
     * Webhook Inter Bolepix — marca VEN PAGA por codigoSolicitacao.
     *
     * @param  array<string, mixed>  $payload
     * @param  bool  $secretJaValidado  true quando o controller já aceitou vendas OU licença (dono)
     * @return array{ok: bool, venda_id?: int, status?: string, motivo?: string}
     */
    public function processarWebhookInter(
        array $payload,
        ?string $headerSecret = null,
        bool $secretJaValidado = false,
    ): array {
        $driver = $this->integracoes->driverCobranca();

        if (! $secretJaValidado) {
            $esperado = trim((string) config('literp.cobranca.webhook_secret', ''));
            $stage = strtolower((string) config('literp.stage', 'local'));

            // Homolog/prod (ou driver real): secret obrigatório — fail-closed.
            if ($esperado === '' && ($stage !== 'local' || $driver !== 'fake')) {
                throw ValidationException::withMessages([
                    'webhook' => 'INTER_WEBHOOK_SECRET não configurado — webhook recusado.',
                ]);
            }
            if ($esperado !== '') {
                if (! is_string($headerSecret) || ! hash_equals($esperado, $headerSecret)) {
                    throw ValidationException::withMessages([
                        'webhook' => 'Secret do webhook Inter inválido.',
                    ]);
                }
            }
        }

        $codigo = (string) (
            $payload['codigoSolicitacao']
            ?? $payload['codigo_solicitacao']
            ?? data_get($payload, 'cobranca.codigoSolicitacao')
            ?? ''
        );
        if ($codigo === '') {
            return ['ok' => false, 'motivo' => 'codigoSolicitacao ausente'];
        }

        $situacao = strtoupper(trim((string) (
            $payload['situacao']
            ?? data_get($payload, 'cobranca.situacao')
            ?? $payload['status']
            ?? ''
        )));
        $pagoClaim = in_array($situacao, ['RECEBIDO', 'PAGO', 'MARCADO_RECEBIDO', 'RECEBIDO_PIX'], true)
            || (bool) ($payload['pago'] ?? false);

        return DB::transaction(function () use ($codigo, $pagoClaim, $payload, $situacao, $driver) {
            $venda = Venda::query()
                ->where('cobranca_codigo_solicitacao', $codigo)
                ->lockForUpdate()
                ->first();

            if (! $venda) {
                return ['ok' => false, 'motivo' => 'venda_nao_encontrada', 'status' => $situacao];
            }

            if ($venda->cobranca_status === self::STATUS_PAGA) {
                return ['ok' => true, 'venda_id' => $venda->id, 'status' => self::STATUS_PAGA];
            }

            // Driver real: não confiar só no payload — confirmar na Inter.
            $pago = $pagoClaim;
            if ($driver !== 'fake') {
                try {
                    $consulta = $this->inter->consultar($codigo);
                    if (! empty($consulta['pago'])) {
                        $this->marcarPaga($venda, array_merge($payload, ['consulta' => $consulta['raw'] ?? $consulta]));

                        return ['ok' => true, 'venda_id' => $venda->id, 'status' => self::STATUS_PAGA];
                    }
                    $pago = false;
                } catch (\Throwable) {
                    if (! $pagoClaim) {
                        return ['ok' => true, 'venda_id' => $venda->id, 'status' => (string) $venda->cobranca_status];
                    }
                    // Claim de pago sem consulta OK: não marca (fail-closed).
                    return ['ok' => false, 'motivo' => 'consulta_inter_indisponivel', 'status' => (string) $venda->cobranca_status];
                }
            }

            if (! $pago) {
                return ['ok' => true, 'venda_id' => $venda->id, 'status' => (string) $venda->cobranca_status];
            }

            $this->marcarPaga($venda, $payload);

            return ['ok' => true, 'venda_id' => $venda->id, 'status' => self::STATUS_PAGA];
        });
    }

    /**
     * @return array{
     *   driver: string,
     *   configurado: bool,
     *   implantado: bool,
     *   webhook_url: string,
     *   require_pagamento: bool,
     *   superfrete: array<string, mixed>,
     *   cobranca: array<string, mixed>
     * }
     */
    public function statusIntegracao(): array
    {
        $status = $this->integracoes->statusPublico();
        $cobranca = $status['cobranca'];
        $base = rtrim((string) config('literp.checkout.public_base_url'), '/');

        return [
            // Campos legados (checkout/status) — preservados.
            'driver' => (string) ($cobranca['driver'] ?? 'fake'),
            'configurado' => (bool) ($cobranca['configurado'] ?? false),
            'implantado' => (bool) ($cobranca['implantado'] ?? false),
            'webhook_url' => $base.'/api/v1/webhooks/bancarios/inter',
            'require_pagamento' => $this->exigePagamentoParaFaturar(),
            'superfrete' => $status['superfrete'],
            'cobranca' => $cobranca,
        ];
    }

    public function exigePagamentoParaFaturar(): bool
    {
        return (bool) config('literp.checkout.require_pagamento', true);
    }

    public function aptaParaFaturarPorCobranca(Venda $venda): bool
    {
        if (! $this->exigePagamentoParaFaturar()) {
            return true;
        }
        $st = $venda->cobranca_status ?: self::STATUS_DISPENSADA;
        if (! in_array($st, [self::STATUS_PAGA, self::STATUS_DISPENSADA], true)) {
            return false;
        }
        // P0-10: Bolepix PAGO deve bater com o total atual da venda (evita TIT > pago).
        if ($st === self::STATUS_PAGA && $venda->cobranca_valor !== null) {
            $pago = number_format((float) $venda->cobranca_valor, 2, '.', '');
            $total = number_format((float) $venda->total, 2, '.', '');
            if (bccomp($pago, $total, 2) !== 0) {
                return false;
            }
        }

        return true;
    }

    /** Mensagem quando aptaParaFaturarPorCobranca=false (UI/API). */
    public function motivoBloqueioFaturamento(Venda $venda): string
    {
        if (! $this->exigePagamentoParaFaturar()) {
            return '';
        }
        $st = $venda->cobranca_status ?: self::STATUS_DISPENSADA;
        if ($st === self::STATUS_PAGA && $venda->cobranca_valor !== null) {
            $pago = number_format((float) $venda->cobranca_valor, 2, '.', '');
            $total = number_format((float) $venda->total, 2, '.', '');
            if (bccomp($pago, $total, 2) !== 0) {
                return "Total da venda ({$total}) difere do Bolepix pago ({$pago}). Cancele/reemitir cobrança ou ajuste a venda.";
            }
        }

        return 'Pagamento pendente — envie o link Bolepix ao cliente (ou sincronize) antes de confirmar o faturamento.';
    }

    /**
     * @param  array<string, mixed>  $raw
     */
    private function marcarPaga(Venda $venda, array $raw): void
    {
        $venda->cobranca_status = self::STATUS_PAGA;
        $venda->cobranca_paga_em = now();
        $venda->cobranca_payload_json = array_merge(
            is_array($venda->cobranca_payload_json) ? $venda->cobranca_payload_json : [],
            ['pagamento' => $raw]
        );
        $venda->save();
    }

    private function findByToken(string $token, bool $lock = false): Venda
    {
        $token = trim($token);
        if ($token === '' || strlen($token) < 16) {
            throw ValidationException::withMessages(['token' => 'Link inválido.']);
        }

        $q = Venda::query()->with('cliente')->where(function ($w) use ($token): void {
            $w->where('checkout_frete_token', $token)
                ->orWhere('checkout_cobranca_token', $token);
        });
        if ($lock) {
            $q->lockForUpdate();
        }
        $venda = $q->first();

        if (! $venda) {
            throw ValidationException::withMessages(['token' => 'Link inválido ou expirado.']);
        }

        return $venda;
    }

    private function modoDoToken(Venda $venda, string $token): string
    {
        if ($venda->checkout_cobranca_token === $token) {
            return 'cobranca';
        }
        if ($venda->checkout_frete_token === $token) {
            return 'frete';
        }

        throw ValidationException::withMessages(['token' => 'Link inválido.']);
    }

    private function assertTokenValido(Venda $venda, string $token, string $esperado): void
    {
        $modo = $this->modoDoToken($venda, $token);
        if ($esperado === 'frete' && $modo !== 'frete') {
            // cobrança token also OK to view frete if still needed
            if ($modo !== 'cobranca') {
                throw ValidationException::withMessages(['token' => 'Este link não é de frete.']);
            }
        }
        if ($esperado === 'cobranca' && $modo !== 'cobranca') {
            // Mesma jornada pública frete → Pix: token de frete vale p/ pagar/sync após emitir.
            $cobrancaNoAr = in_array($venda->cobranca_status, [self::STATUS_PENDENTE, self::STATUS_PAGA], true);
            if (! ($modo === 'frete' && $cobrancaNoAr)) {
                throw ValidationException::withMessages(['token' => 'Este link não é de cobrança.']);
            }
        }

        $expira = $modo === 'frete'
            ? $venda->checkout_frete_expira_em
            : $venda->checkout_cobranca_expira_em;
        if ($expira && $expira->isPast()) {
            throw ValidationException::withMessages(['token' => 'Link expirado. Gere outro no LITERP.']);
        }
    }

    /**
     * @return array{url: string, token: string, expira_em: string|null, cobranca: array<string, mixed>}
     */
    private function linkCobrancaOut(Venda $venda): array
    {
        return [
            'url' => $this->publicUrl((string) $venda->checkout_cobranca_token),
            'token' => (string) $venda->checkout_cobranca_token,
            'expira_em' => $venda->checkout_cobranca_expira_em?->toIso8601String(),
            'cobranca' => [
                'status' => $venda->cobranca_status,
                'codigo_solicitacao' => $venda->cobranca_codigo_solicitacao,
                'pix_copia_cola' => $venda->cobranca_pix_copia_cola,
                'linha_digitavel' => $venda->cobranca_linha_digitavel,
                'valor' => $venda->cobranca_valor !== null
                    ? number_format((float) $venda->cobranca_valor, 2, '.', '')
                    : null,
            ],
        ];
    }

    private function publicUrl(string $token): string
    {
        $base = rtrim((string) config('literp.checkout.public_base_url'), '/');
        if ($base === '') {
            $base = rtrim((string) config('app.frontend_url', config('app.url')), '/');
        }

        return $base.'/p/'.$token;
    }

    private function newToken(): string
    {
        return Str::lower(Str::random(40));
    }
}
