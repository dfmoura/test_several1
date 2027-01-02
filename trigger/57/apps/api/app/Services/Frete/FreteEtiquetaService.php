<?php

namespace App\Services\Frete;

use App\Jobs\EmitirEtiquetaFreteJob;
use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\User;
use App\Models\Venda;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Etiqueta SuperFrete após NF autorizada (ADR-017 / BL-031 / BL-041).
 * Fluxo oficial: cart → checkout → tag/print (developers.superfrete.com).
 * Geração 1ª vez = job Redis; reimpressão com PDF pronto = síncrona rápida.
 */
final class FreteEtiquetaService
{
    public function __construct(
        private readonly SuperFreteClient $client,
    ) {}

    /**
     * Entrada HTTP: reimprime na hora se pronta; senão enfileira (202).
     *
     * @return array{
     *   enfileirado?: bool,
     *   mensagem?: string,
     *   etiqueta_id?: string|null,
     *   status?: string|null,
     *   tracking?: string|null,
     *   print_url?: string|null,
     *   price?: string|null,
     *   frete_etiqueta_job?: string|null,
     *   frete_etiqueta_erro?: string|null,
     *   frete_etiqueta_pronta?: bool,
     *   http_status: int
     * }
     */
    public function solicitarParaFaturamento(Faturamento $fat, ?User $actor = null): array
    {
        $fat->unsetRelation('venda');
        $fat->load(['venda.cliente', 'dfs']);
        $venda = $fat->venda;
        if (! $venda instanceof Venda) {
            throw ValidationException::withMessages(['frete' => 'Faturamento sem venda.']);
        }

        $this->assertElegivel($venda, $fat->dfs);

        // Já liberada: reimpressão síncrona (1 call ou URL local).
        if ($venda->etiquetaFretePronta()) {
            $out = $this->reimprimir($venda);
            $out['enfileirado'] = false;
            $out['frete_etiqueta_pronta'] = true;
            $out['frete_etiqueta_job'] = null;
            $out['frete_etiqueta_erro'] = null;
            $out['http_status'] = 200;

            return $out;
        }

        if ($venda->etiquetaFreteJobEmAndamento()) {
            return [
                'enfileirado' => false,
                'mensagem' => 'Etiqueta já está sendo gerada ('.$venda->frete_etiqueta_job.'). Aguarde.',
                'etiqueta_id' => $venda->frete_etiqueta_id,
                'status' => $venda->frete_etiqueta_status,
                'tracking' => $venda->frete_tracking,
                'print_url' => $venda->frete_etiqueta_print_url,
                'frete_etiqueta_job' => $venda->frete_etiqueta_job,
                'frete_etiqueta_erro' => $venda->frete_etiqueta_erro,
                'frete_etiqueta_pronta' => false,
                'http_status' => 202,
            ];
        }

        DB::transaction(function () use ($venda) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            if ($venda->etiquetaFreteJobEmAndamento()) {
                return;
            }
            $venda->frete_etiqueta_job = Venda::ETIQUETA_JOB_QUEUED;
            $venda->frete_etiqueta_erro = null;
            $venda->frete_etiqueta_job_em = now();
            $venda->save();
        });

        $venda = $venda->fresh() ?? $venda;
        EmitirEtiquetaFreteJob::dispatch($fat->id, $actor?->id)->afterCommit();

        return [
            'enfileirado' => true,
            'mensagem' => 'Geração da etiqueta enfileirada. A impressão libera quando o PDF estiver pronto.',
            'etiqueta_id' => $venda->frete_etiqueta_id,
            'status' => $venda->frete_etiqueta_status,
            'tracking' => $venda->frete_tracking,
            'print_url' => null,
            'frete_etiqueta_job' => Venda::ETIQUETA_JOB_QUEUED,
            'frete_etiqueta_erro' => null,
            'frete_etiqueta_pronta' => false,
            'http_status' => 202,
        ];
    }

    /**
     * Executado pelo worker — gera/paga/imprime com lock (idempotente).
     *
     * @return array{etiqueta_id: string, status: string, tracking: ?string, print_url: ?string, price: ?string}
     */
    public function executarJob(int $faturamentoId): array
    {
        $fat = Faturamento::query()->with(['venda.cliente', 'dfs'])->findOrFail($faturamentoId);
        $venda = $fat->venda;
        if (! $venda instanceof Venda) {
            throw ValidationException::withMessages(['frete' => 'Faturamento sem venda.']);
        }

        $lock = Cache::lock('frete:etiqueta:venda:'.$venda->id, 280);
        if (! $lock->get()) {
            return [
                'etiqueta_id' => (string) ($venda->frete_etiqueta_id ?? ''),
                'status' => (string) ($venda->frete_etiqueta_status ?? ''),
                'tracking' => $venda->frete_tracking,
                'print_url' => $venda->frete_etiqueta_print_url,
                'price' => number_format((float) $venda->frete_valor, 2, '.', ''),
            ];
        }

        try {
            $this->marcarJob($venda->id, Venda::ETIQUETA_JOB_RUNNING);
            // Worker espera o PDF (~2 min) — UI mantém ampulheta enquanto job=RUNNING.
            $out = $this->emitirParaFaturamento($fat->fresh(['venda.cliente', 'dfs']), true);
            $this->limparJob($venda->id);

            return $out;
        } catch (\Throwable $e) {
            $msg = $this->mensagemErro($e);
            $this->marcarJob($venda->id, Venda::ETIQUETA_JOB_ERRO, $msg);
            throw $e;
        } finally {
            $lock->release();
        }
    }

    public function marcarJobFalhou(int $faturamentoId, string $mensagem): void
    {
        $fat = Faturamento::query()->with('venda')->find($faturamentoId);
        if (! $fat?->venda) {
            return;
        }
        $this->marcarJob($fat->venda->id, Venda::ETIQUETA_JOB_ERRO, mb_substr($mensagem, 0, 255));
    }

    /**
     * @return array{etiqueta_id: string, status: string, tracking: ?string, print_url: ?string, price: ?string}
     */
    public function emitirParaFaturamento(Faturamento $fat, bool $aguardarPdf = false): array
    {
        $fat->unsetRelation('venda');
        $fat->load(['venda.cliente', 'dfs']);
        $venda = $fat->venda;
        if (! $venda instanceof Venda) {
            throw ValidationException::withMessages(['frete' => 'Faturamento sem venda.']);
        }

        $dfs = $this->assertElegivel($venda, $fat->dfs);
        $chave = preg_replace('/\D/', '', (string) ($dfs->chave_acesso ?? '')) ?? '';

        // Já paga/liberada no LITERP: só reimprime (atualiza rastreio se vazio).
        if ($venda->etiquetaFretePronta()) {
            if (! $venda->frete_tracking) {
                try {
                    $info = $this->client->consultarPedido((string) $venda->frete_etiqueta_id);
                    if (! empty($info['tracking'])) {
                        $this->persistirEtiqueta(
                            $venda,
                            (string) $venda->frete_etiqueta_id,
                            (string) ($info['status'] ?: $venda->frete_etiqueta_status),
                            (string) $info['tracking'],
                            $venda->frete_etiqueta_print_url,
                        );
                        $venda = $venda->fresh() ?? $venda;
                    }
                } catch (\Throwable) {
                    // reimpressão segue mesmo se o info falhar
                }
            }

            return $this->reimprimir($venda, null, $aguardarPdf);
        }

        // ID local (ex.: pending) — confirma na SuperFrete antes de cobrar de novo.
        if ($venda->frete_etiqueta_id) {
            $jaPaga = $this->sincronizarSeJaPaga($venda, $aguardarPdf);
            if ($jaPaga !== null) {
                return $jaPaga;
            }

            return $this->pagarEImprimir(
                $venda,
                (string) $venda->frete_etiqueta_id,
                (float) $venda->frete_valor,
                $aguardarPdf,
            );
        }

        // Evita cart órfão quando a conta já está no teto de etiquetas aguardando postagem.
        $this->assertLimiteEtiquetasDisponivel();

        $empresa = Empresa::query()->where('ativa', true)->first()
            ?? Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['frete' => 'Empresa não cadastrada.']);
        }
        $dest = $venda->cliente;
        if (! $dest) {
            throw ValidationException::withMessages(['frete' => 'Cliente ausente.']);
        }

        $entrega = $venda->enderecoEntrega();
        if ($entrega !== null) {
            // Cópia em memória: a etiqueta usa o destino da venda sem alterar o cliente.
            $dest = clone $dest;
            foreach (['cep', 'logradouro', 'numero', 'complemento', 'bairro', 'municipio', 'municipio_ibge', 'uf'] as $campo) {
                $dest->{$campo} = $entrega[$campo] ?? null;
            }
            $dest->nome = ($entrega['recebedor'] ?? null) ?: $dest->nome;
            $dest->telefone = ($entrega['telefone'] ?? null) ?: $dest->telefone;
        }

        $this->assertEnderecoEtiqueta($empresa, 'empresa (remetente)');
        $this->assertEnderecoEtiqueta($dest, $entrega !== null ? 'endereço de entrega' : 'cliente (destinatário)');

        $servicoId = (int) $venda->frete_servico_id;
        $declaracao = FreteServicos::exigeDeclaracaoConteudo($servicoId);
        if ($declaracao) {
            $this->assertDestinatarioParaDeclaracao($dest, $servicoId);
        }

        $fromName = $this->nomeComSobrenome(
            trim((string) ($empresa->nome_fantasia ?: $empresa->razao_social)),
            'Loja'
        );
        $toName = $this->nomeComSobrenome(trim((string) $dest->nome), 'Cliente');

        $from = $this->enderecoParte($empresa, $fromName);
        // Loggi: e-mail do remetente (conta ou empresa).
        if ($servicoId === FreteServicos::LOGGI && empty($from['email'])) {
            $from['email'] = trim((string) ($empresa->email ?? '')) ?: null;
        }

        $payload = [
            'from' => $from,
            // Jadlog/Loggi/J&T (e DC-e) exigem CPF/CNPJ do destinatário.
            'to' => $this->enderecoParte($dest, $toName, true),
            'service' => $servicoId,
            'volumes' => [
                'height' => max(1.0, (float) ($venda->frete_altura ?: 15)),
                'width' => max(1.0, (float) ($venda->frete_largura ?: 15)),
                'length' => max(1.0, (float) ($venda->frete_comprimento ?: 15)),
                'weight' => max(0.1, (float) ($venda->frete_peso_kg ?: 1)),
            ],
            'options' => [
                // Piso SuperFrete (Correios): abaixo de R$ 27,00 a API rejeita o pedido.
                'insurance_value' => $this->valorSegurado($venda),
                'use_insurance_value' => true,
                'receipt' => false,
                'own_hand' => false,
                'tags' => [
                    ['tag' => (string) $venda->codigo],
                ],
            ],
            'platform' => (string) config('literp.frete.platform', 'LITERP'),
        ];

        if ($declaracao) {
            // Jadlog/Loggi: NF-e não é aceita — declaração de conteúdo (docs SuperFrete).
            $payload['products'] = $this->produtosDeclaracaoConteudo($venda);
        } else {
            // Correios: number = nº da NF · key = chave de acesso 44.
            $payload['options']['invoice'] = [
                'number' => (string) ($dfs->numero ?? ''),
                'key' => $chave,
            ];
        }

        $criada = $this->client->criarEtiqueta($payload);
        if ($criada['id'] === '') {
            throw ValidationException::withMessages(['frete' => 'SuperFrete não devolveu ID da etiqueta.']);
        }

        DB::transaction(function () use ($venda, $criada) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            $venda->frete_etiqueta_id = $criada['id'];
            $venda->frete_etiqueta_status = 'pending';
            $venda->save();
        });

        return $this->pagarEImprimir(
            $venda->fresh(),
            $criada['id'],
            (float) ($criada['price'] ?: $venda->frete_valor),
            $aguardarPdf,
        );
    }

    /**
     * @return array{etiqueta_id: string, status: string, tracking: ?string, print_url: ?string, price: ?string}
     */
    private function pagarEImprimir(
        Venda $venda,
        string $etiquetaId,
        float $fallbackPrice,
        bool $aguardarPdf = false,
    ): array {
        $this->assertLimiteEtiquetasDisponivel();

        try {
            $pago = $this->client->pagarEtiquetas([$etiquetaId]);
        } catch (ValidationException $e) {
            if ($this->mensagemJaComprado($e)) {
                $synced = $this->sincronizarSeJaPaga($venda, $aguardarPdf);
                if ($synced !== null) {
                    return $synced;
                }
            }
            throw $e;
        }

        try {
            $info = $this->client->consultarPedido($etiquetaId);
        } catch (\Throwable) {
            // Checkout pode ter passado; não perde o ID local se o info atrasar.
            $info = [
                'status' => 'pending',
                'tracking' => $pago['tracking'] ?? null,
                'price' => $pago['price'] ?? $fallbackPrice,
            ];
        }

        $printUrl = (string) ($pago['print_url'] ?? '');
        if ($printUrl === '') {
            $printUrl = $this->aguardarUrlImpressao($etiquetaId, $aguardarPdf);
        }

        // Reconsulta status se esperamos o PDF (pode ter virado released no meio).
        if ($aguardarPdf && $printUrl !== '') {
            try {
                $info = $this->client->consultarPedido($etiquetaId);
            } catch (\Throwable) {
                // mantém $info anterior
            }
        }

        $status = (string) ($info['status'] ?? '');
        // Só marca como liberada quando há PDF — evita "Reimprimir" prematuro.
        if ($printUrl !== '' && ! $this->statusPago($status)) {
            $status = 'released';
        } elseif ($status === '') {
            $status = 'pending';
        }

        $tracking = $info['tracking'] ?: ($pago['tracking'] ?? null);
        $price = $info['price'] ?? $pago['price'] ?? $fallbackPrice;

        $this->persistirEtiqueta(
            $venda,
            $etiquetaId,
            $status,
            $tracking,
            $printUrl !== '' ? $printUrl : null,
        );

        if ($printUrl === '') {
            throw ValidationException::withMessages([
                'frete' => 'Etiqueta paga na SuperFrete, mas o PDF ainda não liberou. Aguarde a ampulheta ou tente de novo em instantes.',
            ]);
        }

        return [
            'etiqueta_id' => $etiquetaId,
            'status' => $status,
            'tracking' => $tracking,
            'print_url' => $printUrl,
            'price' => number_format((float) $price, 2, '.', ''),
        ];
    }

    /**
     * Se a SuperFrete já liberou a etiqueta, alinha o LITERP e reimprime.
     *
     * @return array{etiqueta_id: string, status: string, tracking: ?string, print_url: ?string, price: ?string}|null
     */
    private function sincronizarSeJaPaga(Venda $venda, bool $aguardarPdf = false): ?array
    {
        $etiquetaId = (string) $venda->frete_etiqueta_id;
        if ($etiquetaId === '') {
            return null;
        }

        try {
            $info = $this->client->consultarPedido($etiquetaId);
        } catch (\Throwable) {
            return null;
        }

        if (! $this->statusPago((string) ($info['status'] ?? ''))) {
            return null;
        }

        $this->persistirEtiqueta(
            $venda,
            $etiquetaId,
            (string) $info['status'],
            $info['tracking'] ?? null,
            $venda->frete_etiqueta_print_url,
        );

        return $this->reimprimir($venda->fresh() ?? $venda, $info['price'] ?? null, $aguardarPdf);
    }

    /**
     * @return array{etiqueta_id: string, status: string, tracking: ?string, print_url: ?string, price: ?string}
     */
    private function reimprimir(Venda $venda, ?float $priceOverride = null, bool $aguardarPdf = false): array
    {
        $etiquetaId = (string) $venda->frete_etiqueta_id;
        $cached = trim((string) ($venda->frete_etiqueta_print_url ?? ''));
        $printUrl = $cached !== '' ? $cached : $this->aguardarUrlImpressao($etiquetaId, $aguardarPdf);
        if ($printUrl === '') {
            throw ValidationException::withMessages([
                'frete' => 'SuperFrete não devolveu URL de impressão da etiqueta. Tente em instantes.',
            ]);
        }

        if ($cached === '' && $printUrl !== '') {
            $this->persistirEtiqueta(
                $venda,
                $etiquetaId,
                (string) $venda->frete_etiqueta_status,
                $venda->frete_tracking,
                $printUrl,
            );
        }

        return [
            'etiqueta_id' => $etiquetaId,
            'status' => (string) $venda->frete_etiqueta_status,
            'tracking' => $venda->frete_tracking,
            'print_url' => $printUrl,
            'price' => number_format((float) ($priceOverride ?? $venda->frete_valor), 2, '.', ''),
        ];
    }

    /**
     * tag/print com espera opcional (sandbox costuma liberar o PDF em ~1–2 min).
     */
    private function aguardarUrlImpressao(string $etiquetaId, bool $aguardar): string
    {
        $url = $this->urlImpressao($etiquetaId);
        if ($url !== '' || ! $aguardar) {
            return $url;
        }

        $waitSec = max(0.0, (float) config('literp.frete.pdf_wait_sec', 130));
        $pollSec = max(0, (int) config('literp.frete.pdf_poll_sec', 8));
        $deadline = microtime(true) + $waitSec;

        while (microtime(true) < $deadline) {
            if ($pollSec > 0) {
                sleep($pollSec);
            }
            $url = $this->urlImpressao($etiquetaId);
            if ($url !== '') {
                return $url;
            }
        }

        return '';
    }

    private function urlImpressao(string $etiquetaId): string
    {
        try {
            return (string) ($this->client->imprimirEtiquetas([$etiquetaId])['url'] ?? '');
        } catch (\Throwable) {
            return '';
        }
    }

    private function persistirEtiqueta(
        Venda $venda,
        string $etiquetaId,
        string $status,
        ?string $tracking,
        ?string $printUrl = null,
    ): void {
        DB::transaction(function () use ($venda, $etiquetaId, $status, $tracking, $printUrl) {
            $venda = Venda::query()->where('id', $venda->id)->lockForUpdate()->firstOrFail();
            $venda->frete_etiqueta_id = $etiquetaId;
            $venda->frete_etiqueta_status = $status;
            if ($tracking !== null && $tracking !== '') {
                $venda->frete_tracking = $tracking;
            }
            if ($printUrl !== null && $printUrl !== '') {
                $venda->frete_etiqueta_print_url = mb_substr($printUrl, 0, 512);
            }
            $venda->save();
        });
    }

    private function marcarJob(int $vendaId, string $job, ?string $erro = null): void
    {
        DB::transaction(function () use ($vendaId, $job, $erro) {
            $venda = Venda::query()->where('id', $vendaId)->lockForUpdate()->first();
            if (! $venda) {
                return;
            }
            $venda->frete_etiqueta_job = $job;
            $venda->frete_etiqueta_job_em = now();
            $venda->frete_etiqueta_erro = $erro !== null ? mb_substr($erro, 0, 255) : null;
            $venda->save();
        });
    }

    private function limparJob(int $vendaId): void
    {
        DB::transaction(function () use ($vendaId) {
            $venda = Venda::query()->where('id', $vendaId)->lockForUpdate()->first();
            if (! $venda) {
                return;
            }
            $venda->frete_etiqueta_job = null;
            $venda->frete_etiqueta_erro = null;
            $venda->frete_etiqueta_job_em = null;
            $venda->save();
        });
    }

    private function statusPago(string $status): bool
    {
        return in_array($status, Venda::ETIQUETA_STATUSES_PAGOS, true);
    }

    private function mensagemJaComprado(ValidationException $e): bool
    {
        $flat = [];
        foreach ($e->errors() as $msgs) {
            foreach ((array) $msgs as $m) {
                $flat[] = mb_strtolower((string) $m);
            }
        }
        $txt = implode(' ', $flat);

        return str_contains($txt, 'já comprado')
            || str_contains($txt, 'ja comprado')
            || str_contains($txt, 'already');
    }

    /**
     * Mensagem operacional única (HTTP client + job + UI).
     * Cabe em frete_etiqueta_erro (255).
     */
    public static function mensagemLimiteEtiquetas(?int $emAberto = null): string
    {
        $base = 'Limite SuperFrete de etiquetas aguardando postagem atingido. '
            .'Poste ou cancele etiquetas no painel SuperFrete e tente de novo; '
            .'se precisar de mais limite, fale com o suporte deles.';
        if ($emAberto !== null && $emAberto > 0) {
            $base .= ' ('.$emAberto.' em aberto agora.)';
        }

        return mb_substr($base, 0, 255);
    }

    /**
     * Pré-check via GET /user. Se a API de conta falhar, não bloqueia —
     * o checkout ainda devolve 409 e a mensagem operacional cobre o caso.
     */
    private function assertLimiteEtiquetasDisponivel(): void
    {
        try {
            $conta = $this->client->consultarConta();
        } catch (\Throwable) {
            return;
        }

        if (! array_key_exists('shipments_available', $conta) || $conta['shipments_available'] === null) {
            return;
        }

        if ((int) $conta['shipments_available'] > 0) {
            return;
        }

        $emAberto = isset($conta['shipments']) && $conta['shipments'] !== null
            ? (int) $conta['shipments']
            : null;

        throw ValidationException::withMessages([
            'frete' => self::mensagemLimiteEtiquetas($emAberto),
        ]);
    }

    private function mensagemErro(\Throwable $e): string
    {
        $msg = '';
        if ($e instanceof ValidationException) {
            foreach ($e->errors() as $msgs) {
                foreach ((array) $msgs as $m) {
                    if (is_string($m) && $m !== '') {
                        $msg = $m;
                        break 2;
                    }
                }
            }
        }
        if ($msg === '') {
            $msg = $e->getMessage() !== '' ? $e->getMessage() : 'Falha ao gerar etiqueta.';
        }

        $lower = mb_strtolower($msg);
        // Já normalizada (pré-check / assertOk) — preserva contagem "em aberto" se houver.
        if (str_contains($lower, 'limite superfrete de etiquetas')) {
            return $msg;
        }
        if (str_contains($lower, 'limite de etiquetas')) {
            return self::mensagemLimiteEtiquetas();
        }
        if (str_contains($lower, 'segurado') && (str_contains($lower, 'mínimo') || str_contains($lower, 'minimo'))) {
            $min = number_format((float) config('literp.frete.insurance_min', 27), 2, ',', '.');

            return 'SuperFrete exige seguro mínimo de R$ '.$min.'. Clique em Gerar etiqueta de novo — o sistema já aplica o piso automaticamente.';
        }

        return $msg;
    }

    /**
     * @return DocumentoFiscalSaida
     */
    private function assertElegivel(Venda $venda, mixed $dfs): DocumentoFiscalSaida
    {
        if (($venda->tipo_entrega ?? 'RETIRAR') !== 'TERCEIROS') {
            throw ValidationException::withMessages(['frete' => 'Etiqueta só para entrega Terceiros.']);
        }
        if ($venda->freteManual()) {
            throw ValidationException::withMessages([
                'frete' => 'Frete manual não gera etiqueta SuperFrete — informe cotação SuperFrete se precisar de etiqueta.',
            ]);
        }
        if (! $venda->elegivelEtiquetaSuperFrete()) {
            throw ValidationException::withMessages(['frete' => 'Venda sem frete cotado.']);
        }
        if (! $dfs instanceof DocumentoFiscalSaida || $dfs->status !== 'AUTORIZADO') {
            throw ValidationException::withMessages(['frete' => 'NF precisa estar AUTORIZADA.']);
        }
        $chave = preg_replace('/\D/', '', (string) ($dfs->chave_acesso ?? '')) ?? '';
        if (strlen($chave) !== 44) {
            throw ValidationException::withMessages(['frete' => 'Chave da NF-e inválida para a etiqueta.']);
        }

        return $dfs;
    }

    /**
     * @param  object{cep?: mixed, logradouro?: mixed, numero?: mixed, complemento?: mixed, bairro?: mixed, municipio?: mixed, uf?: mixed, email?: mixed, telefone?: mixed, documento?: mixed}  $ent
     */
    private function assertEnderecoEtiqueta(object $ent, string $rotulo): void
    {
        $cep = preg_replace('/\D/', '', (string) ($ent->cep ?? '')) ?? '';
        $faltam = [];
        if (strlen($cep) !== 8) {
            $faltam[] = 'CEP';
        }
        if (trim((string) ($ent->logradouro ?? '')) === '') {
            $faltam[] = 'logradouro';
        }
        if (trim((string) ($ent->bairro ?? '')) === '') {
            $faltam[] = 'bairro';
        }
        if (trim((string) ($ent->municipio ?? '')) === '') {
            $faltam[] = 'município';
        }
        if (strlen(trim((string) ($ent->uf ?? ''))) !== 2) {
            $faltam[] = 'UF';
        }
        if ($faltam !== []) {
            throw ValidationException::withMessages([
                'frete' => 'Endereço incompleto em '.$rotulo.': '.implode(', ', $faltam).'.',
            ]);
        }
    }

    private function nomeComSobrenome(string $nome, string $prefixo): string
    {
        $nome = trim(preg_replace('/\s+/', ' ', $nome) ?? '');
        if ($nome === '') {
            $nome = $prefixo.' LITERP';
        }
        if (! str_contains($nome, ' ')) {
            $nome = $prefixo.' '.$nome;
        }

        return mb_substr($nome, 0, 32);
    }

    /**
     * @param  object{cep?: mixed, logradouro?: mixed, numero?: mixed, complemento?: mixed, bairro?: mixed, municipio?: mixed, uf?: mixed, email?: mixed, telefone?: mixed, documento?: mixed}  $ent
     * @return array<string, mixed>
     */
    private function enderecoParte(object $ent, string $name, bool $comDocumento = false): array
    {
        $phone = preg_replace('/\D/', '', (string) ($ent->telefone ?? '')) ?? '';
        if ($phone !== '' && (strlen($phone) < 10 || strlen($phone) > 11)) {
            $phone = '';
        }

        $out = [
            'name' => $name,
            'address' => mb_substr(trim((string) ($ent->logradouro ?? '')), 0, 50) ?: 'NA',
            'number' => mb_substr(trim((string) ($ent->numero ?? '')), 0, 10),
            'complement' => mb_substr(trim((string) ($ent->complemento ?? '')), 0, 20) ?: null,
            'district' => mb_substr(trim((string) ($ent->bairro ?? '')), 0, 50) ?: 'NA',
            'city' => mb_substr(trim((string) ($ent->municipio ?? '')), 0, 50) ?: 'NA',
            'state_abbr' => strtoupper(substr(trim((string) ($ent->uf ?? '')), 0, 2)),
            'postal_code' => preg_replace('/\D/', '', (string) ($ent->cep ?? '')) ?? '',
            'email' => ($ent->email ?? null) ?: null,
            'phone' => $phone !== '' ? $phone : null,
        ];
        if ($comDocumento) {
            $out['document'] = preg_replace('/\D/', '', (string) ($ent->documento ?? '')) ?: null;
        }

        return $out;
    }

    private function totalItens(Venda $venda): string
    {
        $frete = (string) ($venda->frete_valor ?? '0');
        $total = (string) ($venda->total ?? '0');

        return bccomp($total, $frete, 2) >= 0 ? bcsub($total, $frete, 2) : $total;
    }

    /** Valor segurado enviado à SuperFrete — nunca abaixo do mínimo da transportadora. */
    private function valorSegurado(Venda $venda): float
    {
        $itens = (float) $this->totalItens($venda);
        $min = (float) config('literp.frete.insurance_min', 27);

        return max($itens, $min);
    }

    /**
     * Declaração de conteúdo (Jadlog/Loggi/J&T): 1 linha por item da venda,
     * quantity=1 e unitary_value = total da linha (evita qtde em metros como “peças”).
     *
     * @return list<array{name: string, quantity: int, unitary_value: float}>
     */
    private function produtosDeclaracaoConteudo(Venda $venda): array
    {
        $venda->loadMissing('itens.produto');
        $out = [];
        foreach ($venda->itens as $item) {
            $nome = trim((string) ($item->produto?->descricao ?? 'Mercadoria'));
            $totalLinha = (float) ($item->total ?? 0);
            if ($totalLinha <= 0) {
                $totalLinha = (float) bcmul((string) ($item->qtde ?? '0'), (string) ($item->preco_unitario ?? '0'), 2);
            }
            if ($totalLinha <= 0) {
                continue;
            }
            $out[] = [
                'name' => mb_substr($nome !== '' ? $nome : 'Mercadoria', 0, 100),
                'quantity' => 1,
                'unitary_value' => round($totalLinha, 2),
            ];
        }
        if ($out === []) {
            $out[] = [
                'name' => 'Mercadorias conforme pedido '.$venda->codigo,
                'quantity' => 1,
                'unitary_value' => round((float) $this->totalItens($venda), 2),
            ];
        }

        return $out;
    }

    private function assertDestinatarioParaDeclaracao(object $dest, int $servicoId): void
    {
        $doc = preg_replace('/\D/', '', (string) ($dest->documento ?? '')) ?? '';
        if (strlen($doc) !== 11 && strlen($doc) !== 14) {
            throw ValidationException::withMessages([
                'frete' => 'Jadlog/Loggi/J&T exigem CPF/CNPJ do cliente. Complete o cadastro do destinatário.',
            ]);
        }
        if (FreteServicos::exigeTelefoneDestinatario($servicoId)) {
            $phone = preg_replace('/\D/', '', (string) ($dest->telefone ?? '')) ?? '';
            if (strlen($phone) < 10 || strlen($phone) > 11) {
                throw ValidationException::withMessages([
                    'frete' => 'J&T exige telefone (DDD+número) do cliente. Complete o cadastro.',
                ]);
            }
        }
    }
}
