<?php

namespace App\Services\Compras;

use App\Models\DfeDocumento;
use App\Models\DfeSyncEstado;
use App\Models\Empresa;
use App\Services\Fiscal\NfeCompraExtractor;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Deposita XMLs oficiais (nfeProc) na caixa DF-e — mesmo cofre/metadados do sync SEFAZ.
 * Usado por: artisan `dfe:importar-xml-pasta` (stage local) e API depósito manual (todos os stages).
 * Não chama o Ambiente Nacional. Não lança estoque/TIT (só inbox → amarrar → assist → receber).
 * Norma: docs/ADR_CAIXA_DFE_NFE_DESTINADAS.md
 */
class DfeImportXmlLocalService
{
    public const MAX_FILE_KB = 5120;

    public const MAX_FILES = 20;

    public const ORIGEM_LOCAL = 'import-xml-local';

    public const ORIGEM_MANUAL = 'deposito-manual';

    public function __construct(
        private readonly NfeCompraExtractor $extractor,
        private readonly DfeTransporteMetaService $transporteMeta,
    ) {}

    /**
     * @return array{
     *   criados: int,
     *   atualizados: int,
     *   ignorados: int,
     *   erros: list<array{arquivo: string, motivo: string}>
     * }
     */
    public function importarPasta(
        Empresa $empresa,
        string $pasta,
        bool $exigirDestinoEmp = true,
    ): array {
        $pasta = rtrim($pasta, DIRECTORY_SEPARATOR);
        if (! is_dir($pasta) || ! is_readable($pasta)) {
            throw new \InvalidArgumentException("Pasta inacessível: {$pasta}");
        }

        $criados = 0;
        $atualizados = 0;
        $ignorados = 0;
        $erros = [];

        $arquivos = glob($pasta.DIRECTORY_SEPARATOR.'*.{xml,XML}', GLOB_BRACE) ?: [];
        sort($arquivos, SORT_STRING);

        $cnpjEmp = preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';

        foreach ($arquivos as $path) {
            $nome = basename($path);
            try {
                $xml = file_get_contents($path);
                if ($xml === false || trim($xml) === '') {
                    $erros[] = ['arquivo' => $nome, 'motivo' => 'Arquivo vazio ou ilegível.'];
                    continue;
                }

                $out = $this->importarXml(
                    $empresa,
                    $xml,
                    $cnpjEmp,
                    $exigirDestinoEmp,
                    $nome,
                    self::ORIGEM_LOCAL,
                );
                if ($out['resultado'] === 'criado') {
                    $criados++;
                } elseif ($out['resultado'] === 'atualizado') {
                    $atualizados++;
                } else {
                    $ignorados++;
                }
            } catch (Throwable $e) {
                $erros[] = ['arquivo' => $nome, 'motivo' => $e->getMessage()];
            }
        }

        $this->atualizarEstadoSyncLocal($empresa, $criados + $atualizados);

        return compact('criados', 'atualizados', 'ignorados', 'erros');
    }

    /**
     * Depósito produto (UI/API) — 1..N arquivos. Destinatário = CNPJ da EMP sempre.
     *
     * @param  list<UploadedFile>  $files
     * @return array{
     *   criados: int,
     *   atualizados: int,
     *   erros: list<array{arquivo: string, motivo: string}>,
     *   documentos: list<DfeDocumento>
     * }
     */
    public function depositarUploads(Empresa $empresa, array $files): array
    {
        if ($files === []) {
            throw new \InvalidArgumentException('Envie ao menos um arquivo XML.');
        }

        if (count($files) > self::MAX_FILES) {
            throw new \InvalidArgumentException(
                'No máximo '.self::MAX_FILES.' arquivos por depósito.',
            );
        }

        $criados = 0;
        $atualizados = 0;
        $erros = [];
        $documentos = [];
        $cnpjEmp = preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';

        foreach ($files as $file) {
            $nome = $file->getClientOriginalName() ?: 'nfe.xml';
            try {
                $xml = $file->get();
                if ($xml === false || trim((string) $xml) === '') {
                    $erros[] = ['arquivo' => $nome, 'motivo' => 'Arquivo vazio ou ilegível.'];
                    continue;
                }

                $out = $this->importarXml(
                    $empresa,
                    (string) $xml,
                    $cnpjEmp,
                    true,
                    $nome,
                    self::ORIGEM_MANUAL,
                );
                if ($out['resultado'] === 'criado') {
                    $criados++;
                } else {
                    $atualizados++;
                }
                $documentos[] = $out['documento'];
            } catch (Throwable $e) {
                $erros[] = ['arquivo' => $nome, 'motivo' => $e->getMessage()];
            }
        }

        $this->registrarDepositoManual($empresa, $criados + $atualizados);

        return compact('criados', 'atualizados', 'erros', 'documentos');
    }

    /**
     * @return array{resultado: 'criado'|'atualizado', documento: DfeDocumento}
     */
    public function importarXml(
        Empresa $empresa,
        string $xml,
        ?string $cnpjEmp = null,
        bool $exigirDestinoEmp = true,
        ?string $rotuloArquivo = null,
        string $origem = self::ORIGEM_LOCAL,
    ): array {
        $cnpjEmp ??= preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';

        try {
            $compra = $this->extractor->extractCompra($xml);
        } catch (Throwable $e) {
            throw new \InvalidArgumentException(
                'XML inválido'.($rotuloArquivo ? " ({$rotuloArquivo})" : '').': '.$e->getMessage(),
                0,
                $e,
            );
        }

        $chave = preg_replace('/\D/', '', (string) ($compra['chave_nfe'] ?? '')) ?: null;
        if ($chave === null || strlen($chave) !== 44) {
            throw new \InvalidArgumentException('Chave de acesso ausente ou inválida (44 dígitos).');
        }

        $dest = preg_replace('/\D/', '', (string) ($compra['dest_cnpj'] ?? $compra['dest_cpf'] ?? '')) ?: '';
        if ($exigirDestinoEmp && $cnpjEmp !== '' && $dest !== '' && $dest !== $cnpjEmp) {
            throw new \InvalidArgumentException(
                "Destinatário {$dest} ≠ CNPJ da EMP {$cnpjEmp}.",
            );
        }

        $emit = $compra['emit'] ?? [];
        $emitCnpj = isset($emit['cnpj_cpf'])
            ? (preg_replace('/\D/', '', (string) $emit['cnpj_cpf']) ?: null)
            : null;
        $emitNome = isset($emit['razao_social'])
            ? mb_substr((string) $emit['razao_social'], 0, 120)
            : null;

        $diskPath = sprintf('dfe-documentos/%d/%s.xml', $empresa->id, $chave);
        Storage::disk((string) config('erp.dfe.xml_disk', 'local'))->put($diskPath, $xml);
        $sha = hash('sha256', $xml);

        $transp = $this->transporteMeta->extrairDeXml($xml);

        $row = DfeDocumento::query()
            ->where('empresa_id', $empresa->id)
            ->where('chave', $chave)
            ->first();

        $payload = [
            'schema_dfe' => 'procNFe_v4.00.xsd',
            'chave' => $chave,
            'modelo' => $compra['modelo'] ?? ($chave ? substr($chave, 20, 2) : null),
            'serie' => isset($compra['serie']) ? (string) $compra['serie'] : null,
            'numero' => isset($compra['numero']) ? (string) $compra['numero'] : null,
            'data_emissao' => $compra['data_emissao'] ?? null,
            'emit_cnpj' => $emitCnpj,
            'emit_nome' => $emitNome,
            'transp_cnpj' => $transp['cnpj'],
            'transp_nome' => $transp['nome'],
            'transp_extraido' => true,
            'valor_total' => $compra['valor_nf'] ?? null,
            'xml_path' => $diskPath,
            'xml_sha256' => $sha,
            'resumo' => [
                'schema' => 'procNFe_v4.00.xsd',
                'origem' => $origem,
                'arquivo' => $rotuloArquivo,
            ],
        ];

        if ($row) {
            if (! in_array($row->situacao, [
                DfeDocumento::SITUACAO_AMARRADA,
                DfeDocumento::SITUACAO_RECEBIDA,
            ], true)) {
                $payload['situacao'] = DfeDocumento::SITUACAO_DISPONIVEL;
            }
            $row->fill($payload)->save();

            return ['resultado' => 'atualizado', 'documento' => $row->fresh()];
        }

        $nsu = $this->nsuLocalEstavel($chave);

        $novo = DfeDocumento::query()->create([
            ...$payload,
            'empresa_id' => $empresa->id,
            'nsu' => $nsu,
            'situacao' => DfeDocumento::SITUACAO_DISPONIVEL,
        ]);

        return ['resultado' => 'criado', 'documento' => $novo];
    }

    /**
     * NSU sintético estável (≤20) — não colide com NSU SEFAZ numérico puro.
     */
    private function nsuLocalEstavel(string $chave): string
    {
        return 'L'.substr($chave, -15);
    }

    private function atualizarEstadoSyncLocal(Empresa $empresa, int $processados): void
    {
        if ($processados <= 0) {
            return;
        }

        $estado = DfeSyncEstado::query()->firstOrCreate(
            ['empresa_id' => $empresa->id],
            [
                'ultimo_nsu' => '0',
                'sync_status' => DfeSyncEstado::STATUS_IDLE,
                'ano_alvo_hidratacao' => (int) now()->year,
            ],
        );

        $estado->fill([
            'sync_status' => DfeSyncEstado::STATUS_IDLE,
            'sync_mensagem' => sprintf(
                'Importação local de XML: %d arquivo(s) na caixa (sync SEFAZ desligado em local).',
                $processados,
            ),
            'ultima_sync_em' => now(),
            'primeira_hidratacao_completa' => true,
            'ano_alvo_hidratacao' => (int) now()->year,
        ])->save();
    }

    /**
     * Mensagem operacional leve — não marca hidratação DF-e nem finge sync SEFAZ.
     */
    private function registrarDepositoManual(Empresa $empresa, int $processados): void
    {
        if ($processados <= 0) {
            return;
        }

        $estado = DfeSyncEstado::query()->firstOrCreate(
            ['empresa_id' => $empresa->id],
            [
                'ultimo_nsu' => '0',
                'sync_status' => DfeSyncEstado::STATUS_IDLE,
                'ano_alvo_hidratacao' => (int) now()->year,
            ],
        );

        if ($estado->sync_status === DfeSyncEstado::STATUS_RUNNING) {
            return;
        }

        $estado->fill([
            'sync_mensagem' => sprintf(
                'Depósito manual: %d XML na caixa (sem lançar estoque — amarre à OC para receber).',
                $processados,
            ),
        ])->save();
    }
}
