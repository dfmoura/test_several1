<?php

namespace App\Services\Dfe;

use App\Jobs\SyncDfeCaixaJob;
use App\Models\DfeSyncEstado;
use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\User;
use App\Services\A1\CertificadoA1Service;
use App\Services\Entrada\EntradaXmlService;
use App\Services\Fiscal\NfeChaveAcesso;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Caixa DF-e estacionária (ADR-003 / padrão 43).
 * UI lê só banco local; sync apenas enfileira.
 */
final class DfeCaixaService
{
    /** Marcador estável em last_error após cStat 656 (cooldown sem migration). */
    public const MARCA_CONSUMO_INDEVIDO = 'consumo indevido';

    public function __construct(
        private readonly DfeDistribuicaoPort $dfe,
        private readonly DfeDistribuicaoClient $dfeClient,
        private readonly EntradaXmlService $entradas,
        private readonly CertificadoA1Service $a1,
    ) {}

    /**
     * Motivo legível se não puder sincronizar agora (UI + gate de enqueue).
     */
    public function motivoBloqueio(?Empresa $empresa = null): ?string
    {
        $empresa ??= Empresa::query()->first();
        if (! $empresa) {
            return 'Empresa não cadastrada. Cadastre o CNPJ em Empresa antes de atualizar do fisco.';
        }

        $stage = strtolower((string) config('literp.stage', 'local'));
        $driver = strtolower((string) config('literp.dfe.driver', 'sefaz'));

        if ($stage === 'local') {
            // Local: adapter de pasta — não exige A1.
            return null;
        }

        if ($driver !== 'fake' && ! $this->a1->aptoOperacional($empresa)) {
            return 'A1 apto é obrigatório para sync DF-e em homolog/prod. Envie o certificado .pfx com CNPJ idêntico ao da empresa.';
        }

        $cooldown = $this->motivoCooldownConsumoIndevido();
        if ($cooldown !== null) {
            return $cooldown;
        }

        return null;
    }

    /**
     * Bloqueio pós-cStat 656: last_sync_at + marca em last_error, sem coluna extra.
     */
    public function motivoCooldownConsumoIndevido(): ?string
    {
        $estado = DfeSyncEstado::query()->first();
        if ($estado === null || $estado->last_sync_at === null) {
            return null;
        }

        $msg = mb_strtolower((string) ($estado->last_error ?? ''));
        if (! str_contains($msg, self::MARCA_CONSUMO_INDEVIDO)) {
            return null;
        }

        $janela = max(1, (int) config('literp.dfe.cooldown_consumo_indevido_min', 60));
        $liberaEm = $estado->last_sync_at->copy()->addMinutes($janela);
        if (now()->gte($liberaEm)) {
            return null;
        }

        $restantes = (int) max(1, now()->diffInMinutes($liberaEm));

        return 'Aguarde ~'.$restantes.' min — o fisco limitou consultas ('.self::MARCA_CONSUMO_INDEVIDO.'). Não clique de novo agora.';
    }

    /**
     * @return array<string, mixed>
     */
    public function status(?Empresa $empresa = null): array
    {
        $empresa ??= Empresa::query()->first();
        $estado = $this->estadoOuCriar();
        $stage = (string) config('literp.stage', 'local');
        $a1Apto = $empresa ? $this->a1->aptoOperacional($empresa) : false;
        $bloqueio = $this->motivoBloqueio($empresa);
        $emAndamento = in_array($estado->sync_status, [
            DfeSyncEstado::STATUS_QUEUED,
            DfeSyncEstado::STATUS_RUNNING,
        ], true);
        $pode = $bloqueio === null && ! $emAndamento;

        return [
            'stage' => $stage,
            'sync_sefaz_habilitado' => $stage !== 'local',
            'empresa_ok' => (bool) $empresa,
            'empresa_cnpj' => $empresa?->cnpj,
            'a1_apto' => $a1Apto,
            'pode_sincronizar' => $pode,
            'sync_bloqueio' => $bloqueio,
            'proximo_passo' => $this->proximoPasso($empresa, $a1Apto, $bloqueio),
            'estado' => [
                'ult_nsu' => $estado->ult_nsu,
                'max_nsu' => $estado->max_nsu,
                'sync_status' => $estado->sync_status,
                'modo' => $estado->modo,
                'last_sync_at' => $estado->last_sync_at?->toIso8601String(),
                'last_enqueue_at' => $estado->last_enqueue_at?->toIso8601String(),
                'last_error' => $estado->last_error,
                'docs_importados' => $estado->docs_importados,
            ],
            'caixa' => [
                'na_caixa' => DocumentoEntrada::query()->where('status', 'NA_CAIXA')->count(),
                'origem_dfe' => DocumentoEntrada::query()->where('origem', 'DFE')->count(),
                'origem_upload' => DocumentoEntrada::query()->where('origem', 'UPLOAD')->count(),
            ],
            'driver' => (string) config('literp.dfe.driver', 'sefaz'),
            'avisos' => array_values(array_filter([
                $stage === 'local'
                    ? 'Em local não há Ambiente Nacional: Atualizar importa XMLs da pasta lab (dfe-inbox) destinados ao CNPJ da empresa.'
                    : null,
                $stage === 'homolog' && config('literp.dfe.driver') === 'sefaz'
                    ? 'Homolog consulta o AN de homologação: NF-e comerciais reais quase nunca aparecem. Para notas de produção use ERP_STAGE=production (virada consciente) ou upload do XML.'
                    : null,
                $bloqueio,
                $stage !== 'local' && config('literp.dfe.driver') === 'fake'
                    ? 'DFE_DRIVER=fake: simula notas destinadas ao CNPJ (sem AN real).'
                    : null,
                $stage !== 'local' && config('literp.dfe.driver') === 'sefaz' && $a1Apto && $bloqueio === null
                    ? 'Atualizar consulta o Ambiente Nacional (NFeDistribuicaoDFe) com o A1 do cofre.'
                    : null,
                'Plano B eterno: upload do XML em Entradas (não depende do sync).',
            ])),
        ];
    }

    /**
     * @return array{enfileirado: bool, mensagem: string, estado: array<string, mixed>, pode_sincronizar?: bool, sync_bloqueio?: ?string}
     */
    public function enfileirarSync(string $modo = 'delta'): array
    {
        if (! in_array($modo, ['delta', 'hidratar'], true)) {
            throw ValidationException::withMessages(['modo' => 'Use delta ou hidratar.']);
        }

        $bloqueio = $this->motivoBloqueio();
        if ($bloqueio !== null) {
            throw ValidationException::withMessages(['sync' => [$bloqueio]]);
        }

        $estado = $this->estadoOuCriar();
        if (in_array($estado->sync_status, [DfeSyncEstado::STATUS_QUEUED, DfeSyncEstado::STATUS_RUNNING], true)) {
            // TTL: job evicted / worker morto não trava a caixa para sempre (P0-09).
            $ancora = $estado->last_enqueue_at ?? $estado->updated_at ?? null;
            $orfao = $ancora === null || $ancora->lt(now()->subMinutes(15));
            if ($orfao) {
                $estado->sync_status = DfeSyncEstado::STATUS_IDLE;
                $estado->last_error = 'Sync órfão liberado automaticamente (timeout 15 min).';
                $estado->save();
            } else {
                $st = $this->status();

                return [
                    'enfileirado' => false,
                    'mensagem' => 'Já existe sync em andamento ('.$estado->sync_status.').',
                    'estado' => $st['estado'],
                    'pode_sincronizar' => false,
                    'sync_bloqueio' => null,
                ];
            }
        }

        $estado->sync_status = DfeSyncEstado::STATUS_QUEUED;
        $estado->modo = $modo;
        $estado->last_enqueue_at = now();
        $estado->last_error = null;
        $estado->save();

        SyncDfeCaixaJob::dispatch($modo);

        $stage = (string) config('literp.stage', 'local');
        $st = $this->status();

        return [
            'enfileirado' => true,
            'mensagem' => $stage === 'local'
                ? 'Job enfileirado (local: importa dfe-inbox → caixa, sem AN).'
                : 'Sync DF-e enfileirado (Ambiente Nacional / driver '.config('literp.dfe.driver').').',
            'estado' => $st['estado'],
            'pode_sincronizar' => false,
            'sync_bloqueio' => null,
        ];
    }

    /**
     * @return array<string, mixed>
     */
    public function executarSync(string $modo = 'delta'): array
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            $this->marcarErro('Empresa não cadastrada. Cadastre o CNPJ em Empresa antes de atualizar do fisco.');

            return ['chamado' => false, 'importados' => 0, 'mensagem' => 'Empresa não cadastrada.'];
        }

        $bloqueio = $this->motivoBloqueio($empresa);
        if ($bloqueio !== null) {
            $this->marcarErro($bloqueio);

            return ['chamado' => false, 'importados' => 0, 'mensagem' => $bloqueio];
        }

        $estado = $this->estadoOuCriar();
        $estado->sync_status = DfeSyncEstado::STATUS_RUNNING;
        $estado->modo = $modo;
        $estado->save();

        try {
            $dist = $this->dfe->distPorNsu($empresa, (int) $estado->ult_nsu);
            $importados = 0;
            $falhas = 0;
            $pulados = 0;
            foreach ($dist['documentos'] as $doc) {
                $schema = strtolower((string) ($doc['schema'] ?? ''));
                // Eventos AN não são NF-e de entrada — não abortar o lote (P0-08).
                if ($schema !== '' && (str_contains($schema, 'resevento') || str_contains($schema, 'procevento'))) {
                    $pulados++;

                    continue;
                }
                try {
                    $res = $this->entradas->ingestNfeXml(
                        $doc['xml'],
                        null,
                        $empresa,
                        'DFE',
                        (int) $doc['nsu'],
                        (string) ($doc['schema'] ?? ''),
                    );
                    if ($res['criado']) {
                        $importados++;
                    }
                } catch (\Throwable $docEx) {
                    $falhas++;
                    // Continua o lote — um XML inválido/divergente não congela ult_nsu.
                    report($docEx);
                }
            }

            // Sempre avança NSU do retorno AN, mesmo com falhas pontuais.
            $estado->ult_nsu = (int) ($dist['ult_nsu'] ?? $estado->ult_nsu);
            $estado->max_nsu = (int) ($dist['max_nsu'] ?? $estado->max_nsu);
            $estado->docs_importados = (int) $estado->docs_importados + $importados;
            $estado->sync_status = DfeSyncEstado::STATUS_IDLE;
            $estado->last_sync_at = now();
            $estado->last_error = $falhas > 0
                ? "Sync ok com {$falhas} falha(s) de documento (NSU avançou)."
                : null;
            $estado->save();

            $msg = $dist['mensagem'] ?? 'Sync concluído.';
            if ($falhas > 0 || $pulados > 0) {
                $msg .= " · importados={$importados} falhas={$falhas} eventos_pulados={$pulados}";
            }

            return [
                'chamado' => (bool) ($dist['chamado'] ?? false),
                'importados' => $importados,
                'mensagem' => $msg,
                'ambiente' => $dist['ambiente'] ?? null,
            ];
        } catch (\Throwable $e) {
            $this->marcarErro($e->getMessage());

            return [
                'chamado' => false,
                'importados' => 0,
                'mensagem' => $e->getMessage(),
            ];
        }
    }

    /**
     * Busca pontual no AN por chave (consChNFe) e ingere na caixa — padrão 43.
     * Exige empresa + A1 apto em homolog/prod (ou DFE_DRIVER=fake).
     *
     * @param  list<string>  $chaves
     * @return array{ok: int, falhas: list<array{chave: string, erro: string}>, docs: list<array<string, mixed>>}
     */
    public function buscarPorChaves(array $chaves, ?User $user = null): array
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages([
                'empresa' => 'Empresa não cadastrada. Cadastre o CNPJ antes de buscar por chave.',
            ]);
        }

        $stage = strtolower((string) config('literp.stage', 'local'));
        $driver = strtolower((string) config('literp.dfe.driver', 'sefaz'));
        if ($stage === 'local' && $driver !== 'fake') {
            throw ValidationException::withMessages([
                'stage' => 'Buscar por chave exige ERP_STAGE=homolog|production (notas comerciais reais = production) ou DFE_DRIVER=fake.',
            ]);
        }
        if ($driver !== 'fake' && ! $this->a1->aptoOperacional($empresa)) {
            throw ValidationException::withMessages([
                'a1' => 'A1 apto obrigatório (CNPJ idêntico ao da empresa).',
            ]);
        }

        $cooldown = $this->motivoCooldownConsumoIndevido();
        if ($cooldown !== null) {
            throw ValidationException::withMessages(['sync' => $cooldown]);
        }

        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';
        $cuf = NfeChaveAcesso::cuf((string) ($empresa->uf ?: 'MG'));
        $tpAmb = in_array($stage, ['production', 'prod', 'producao'], true) ? 1 : 2;

        $ok = 0;
        $falhas = [];
        $docs = [];
        $material = null;

        try {
            $material = $driver === 'fake'
                ? ['path' => '', 'senha' => '']
                : $this->a1->materializar();

            foreach ($chaves as $raw) {
                $chave = preg_replace('/\D/', '', (string) $raw) ?: '';
                if (strlen($chave) !== 44) {
                    $falhas[] = ['chave' => (string) $raw, 'erro' => 'Chave inválida (precisa 44 dígitos).'];

                    continue;
                }

                try {
                    $ret = $this->dfeClient->consChNFe(
                        $cnpj,
                        $cuf,
                        $chave,
                        $material['path'],
                        $material['senha'],
                        $tpAmb,
                    );

                    if ($ret->consumoIndevido()) {
                        $this->marcarErro('SEFAZ '.self::MARCA_CONSUMO_INDEVIDO.' (cStat 656) em consChNFe.');
                        $falhas[] = [
                            'chave' => $chave,
                            'erro' => 'SEFAZ consumo indevido (656). Aguarde o cooldown antes de tentar de novo.',
                        ];
                        break;
                    }

                    $xml = null;
                    $schema = 'procNFe';
                    foreach ($ret->documentos as $zip) {
                        if (str_contains($zip->xml, '<infNFe')
                            || str_contains(strtolower($zip->schema), 'procnfe')
                        ) {
                            $xml = $zip->xml;
                            $schema = $zip->schema ?: $schema;
                            break;
                        }
                        // resumo: ainda ingere — UI oferece "Buscar XML completo"
                        if ($xml === null && (str_contains($zip->xml, '<resNFe') || str_contains(strtolower($zip->schema), 'resnfe'))) {
                            $xml = $zip->xml;
                            $schema = $zip->schema ?: 'resNFe';
                        }
                    }

                    if ($xml === null) {
                        $falhas[] = [
                            'chave' => $chave,
                            'erro' => 'Fisco sem XML (cStat '.$ret->cStat.' — '.$ret->xMotivo.'). Stage='.$stage.'.',
                        ];

                        continue;
                    }

                    $ingest = $this->entradas->ingestNfeXml(
                        $xml,
                        $user,
                        $empresa,
                        'DFE',
                        nsu: null,
                        schemaDfe: $schema,
                    );
                    $doc = $ingest['documento'];
                    $docs[] = [
                        'id' => $doc->id,
                        'chave' => $doc->chave,
                        'criado' => (bool) $ingest['criado'],
                        'schema' => $schema,
                        'status' => $doc->status,
                    ];
                    $ok++;
                } catch (\Throwable $e) {
                    $falhas[] = ['chave' => $chave, 'erro' => $e->getMessage()];
                }
            }
        } finally {
            $this->a1->liberar($material);
        }

        return compact('ok', 'falhas', 'docs');
    }

    /**
     * Lab: importa XMLs de uma pasta para a caixa (origem DFE), sem SEFAZ.
     *
     * @return array{importados: int, ignorados: int, erros: list<string>}
     */
    public function importarPasta(string $dir, ?User $user = null): array
    {
        $empresa = Empresa::query()->first();
        if (! $empresa) {
            throw ValidationException::withMessages(['empresa' => 'Cadastre a empresa antes.']);
        }
        if (! is_dir($dir)) {
            throw ValidationException::withMessages(['pasta' => 'Pasta inexistente: '.$dir]);
        }

        $importados = 0;
        $ignorados = 0;
        $erros = [];
        $files = glob(rtrim($dir, '/').'/*.xml') ?: [];
        sort($files);

        foreach ($files as $i => $file) {
            try {
                $xml = file_get_contents($file);
                if ($xml === false || trim($xml) === '') {
                    $erros[] = basename($file).': vazio';

                    continue;
                }
                $res = $this->entradas->ingestNfeXml(
                    $xml,
                    $user,
                    $empresa,
                    'IMPORT',
                    nsu: $i + 1,
                    schemaDfe: 'resNFe-lab',
                );
                if ($res['criado']) {
                    $importados++;
                } else {
                    $ignorados++;
                }
            } catch (\Throwable $e) {
                $erros[] = basename($file).': '.$e->getMessage();
            }
        }

        $estado = $this->estadoOuCriar();
        $estado->docs_importados = (int) $estado->docs_importados + $importados;
        $estado->last_sync_at = now();
        $estado->save();

        return compact('importados', 'ignorados', 'erros');
    }

    private function proximoPasso(?Empresa $empresa, bool $a1Apto, ?string $bloqueio): string
    {
        if (! $empresa) {
            return 'cadastrar_empresa';
        }
        $stage = strtolower((string) config('literp.stage', 'local'));
        $driver = strtolower((string) config('literp.dfe.driver', 'sefaz'));
        if ($stage !== 'local' && $driver !== 'fake' && ! $a1Apto) {
            return 'certificado_a1';
        }
        if ($bloqueio !== null && str_contains(mb_strtolower($bloqueio), self::MARCA_CONSUMO_INDEVIDO)) {
            return 'aguardar_cooldown';
        }
        if ($stage === 'homolog' && $driver === 'sefaz') {
            return 'sync_ou_upload_xml';
        }

        return 'atualizar_do_fisco';
    }

    private function estadoOuCriar(): DfeSyncEstado
    {
        return DB::transaction(function () {
            $row = DfeSyncEstado::query()->lockForUpdate()->first();
            if ($row) {
                return $row;
            }

            return DfeSyncEstado::query()->create([
                'ult_nsu' => 0,
                'max_nsu' => 0,
                'sync_status' => DfeSyncEstado::STATUS_IDLE,
                'modo' => 'delta',
            ]);
        });
    }

    /** Público para buscar-xml / consChNFe pontual registrar cooldown 656. */
    public function marcarErro(string $msg): void
    {
        $estado = $this->estadoOuCriar();
        $estado->sync_status = DfeSyncEstado::STATUS_ERRO;
        $estado->last_error = mb_substr($msg, 0, 500);
        // last_sync_at ancora o cooldown 656 mesmo em erro.
        if (str_contains(mb_strtolower($msg), self::MARCA_CONSUMO_INDEVIDO)) {
            $estado->last_sync_at = now();
        }
        $estado->save();
    }
}
