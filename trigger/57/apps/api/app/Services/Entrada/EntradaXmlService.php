<?php

namespace App\Services\Entrada;

use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\User;
use App\Support\Cnpj;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

final class EntradaXmlService
{
    public function __construct(
        private readonly NfeXmlParser $nfeParser,
    ) {}

    /**
     * @return array{documento: DocumentoEntrada, preview: array<string, mixed>, warnings: list<string>}
     */
    public function uploadNfe(UploadedFile $arquivo, User $user, Empresa $empresa): array
    {
        $ext = strtolower($arquivo->getClientOriginalExtension() ?: '');
        if ($ext !== 'xml') {
            throw ValidationException::withMessages(['arquivo' => 'Envie um arquivo .xml.']);
        }

        $xml = file_get_contents($arquivo->getRealPath() ?: $arquivo->getPathname());
        if ($xml === false || trim($xml) === '') {
            throw ValidationException::withMessages(['arquivo' => 'Não foi possível ler o XML.']);
        }

        return $this->ingestNfeXml($xml, $user, $empresa, 'UPLOAD');
    }

    /**
     * Ingestão única (upload manual ou DF-e/import pasta) → mesmo espelho/preview.
     *
     * @return array{documento: DocumentoEntrada, preview: array<string, mixed>, warnings: list<string>, criado: bool}
     */
    public function ingestNfeXml(
        string $xml,
        ?User $user,
        Empresa $empresa,
        string $origem = 'UPLOAD',
        ?int $nsu = null,
        ?string $schemaDfe = null,
    ): array {
        $origem = strtoupper($origem);
        if (! in_array($origem, ['UPLOAD', 'DFE', 'IMPORT'], true)) {
            throw ValidationException::withMessages(['origem' => 'Origem inválida.']);
        }

        $parsed = $this->nfeParser->parse($xml);
        $warnings = $parsed['warnings'];

        $destCnpj = Cnpj::onlyDigits((string) ($parsed['destinatario']['documento'] ?? ''));
        $empCnpj = Cnpj::onlyDigits($empresa->cnpj);
        // Resumo AN não traz dest; documentos destinados à empresa herdam o CNPJ local.
        if (! $destCnpj && in_array(strtoupper($origem), ['DFE', 'IMPORT'], true) && $empCnpj) {
            $destCnpj = $empCnpj;
            $parsed['destinatario']['documento'] = $empCnpj;
        }
        if ($destCnpj && $destCnpj !== $empCnpj) {
            $warnings[] = 'DEST_DIVERGENTE: destinatário do XML ('.Cnpj::format($destCnpj).') ≠ CNPJ da empresa ('.Cnpj::format($empCnpj).').';
            if (config('literp.stage') === 'production') {
                throw ValidationException::withMessages([
                    'arquivo' => 'Em produção o destinatário do XML deve ser o CNPJ desta instalação.',
                ]);
            }
        }
        if (! $destCnpj) {
            $warnings[] = 'Destinatário sem CNPJ/CPF no XML.';
        }

        $chave = $parsed['chave'];
        if ($chave) {
            $existente = DocumentoEntrada::query()->where('chave', $chave)->first();
            if ($existente) {
                if (in_array($origem, ['DFE', 'IMPORT'], true)) {
                    return [
                        'documento' => $existente,
                        'preview' => is_array($existente->preview) ? $existente->preview : [],
                        'warnings' => is_array($existente->warnings) ? $existente->warnings : [],
                        'criado' => false,
                    ];
                }

                // Upload do XML completo sobre resumo AN já na caixa (mesma chave).
                $previewExist = is_array($existente->preview) ? $existente->preview : [];
                $itensExist = is_array($previewExist['itens'] ?? null) ? $previewExist['itens'] : [];
                $ehResumo = ! empty($previewExist['resumo']) || $itensExist === [];
                if ($origem === 'UPLOAD'
                    && $existente->status === 'NA_CAIXA'
                    && $ehResumo
                    && empty($parsed['resumo'])
                ) {
                    $up = $this->substituirXmlCompleto($existente, $xml, $schemaDfe, $user);

                    return [
                        'documento' => $up['documento'],
                        'preview' => $up['preview'],
                        'warnings' => $up['warnings'],
                        'criado' => false,
                    ];
                }

                throw ValidationException::withMessages([
                    'arquivo' => 'Já existe documento de entrada com esta chave ('.$chave.').',
                ]);
            }
        }

        $codigo = $this->nextCodigo();
        $path = 'entradas/'.$codigo.'.xml';
        Storage::disk('local')->put($path, $xml);

        $preview = [
            'tipo' => $parsed['tipo'],
            'chave' => $chave,
            'numero' => $parsed['numero'],
            'serie' => $parsed['serie'],
            'emitido_em' => $parsed['emitido_em'],
            'emitente' => $parsed['emitente'],
            'destinatario' => $parsed['destinatario'],
            'valor_total' => $parsed['valor_total'],
            'itens' => $parsed['itens'],
            'resumo' => ! empty($parsed['resumo']),
            'estoque' => [
                'auto' => false,
                'mensagem' => ! empty($parsed['resumo'])
                    ? 'Resumo do fisco — busque o XML completo antes de confirmar estoque.'
                    : 'XML assiste; estoque só após confirmação humana (BL-006).',
            ],
        ];

        $doc = DB::transaction(function () use (
            $codigo, $chave, $parsed, $path, $preview, $warnings, $user, $destCnpj, $origem, $nsu, $schemaDfe
        ) {
            return DocumentoEntrada::query()->create([
                'codigo' => $codigo,
                'tipo' => 'NFE',
                'chave' => $chave,
                'status' => 'NA_CAIXA',
                'origem' => $origem === 'IMPORT' ? 'DFE' : $origem,
                'nsu' => $nsu,
                'schema_dfe' => $schemaDfe,
                'numero' => $parsed['numero'],
                'serie' => $parsed['serie'],
                'emitido_em' => $this->parseDate($parsed['emitido_em']),
                'emitente_cnpj' => $parsed['emitente']['documento'] ?? null,
                'emitente_nome' => $parsed['emitente']['nome'] ?? null,
                'destinatario_cnpj' => $destCnpj ?: null,
                'valor_total' => $parsed['valor_total'],
                'xml_path' => $path,
                'preview' => $preview,
                'warnings' => $warnings,
                'uploaded_by' => $user?->id,
            ]);
        });

        return [
            'documento' => $doc,
            'preview' => $preview,
            'warnings' => $warnings,
            'criado' => true,
        ];
    }

    /**
     * @return array{items: \Illuminate\Support\Collection<int, DocumentoEntrada>, meta: array{page: int, per_page: int, total: int, last_page: int}}
     */
    public function listar(int $page = 1, int $perPage = 50): array
    {
        $page = max(1, $page);
        $perPage = min(100, max(1, $perPage));
        $p = DocumentoEntrada::query()
            ->orderByDesc('id')
            ->paginate($perPage, ['*'], 'page', $page);

        return [
            'items' => collect($p->items()),
            'meta' => \App\Support\Paginacao::meta($p),
        ];
    }

    public function detalhe(int $id): DocumentoEntrada
    {
        return DocumentoEntrada::query()->findOrFail($id);
    }

    /**
     * Substitui resumo AN pelo XML completo (mesma chave), mantendo código/NSU.
     *
     * @return array{documento: DocumentoEntrada, preview: array<string, mixed>, warnings: list<string>}
     */
    public function substituirXmlCompleto(
        DocumentoEntrada $doc,
        string $xml,
        ?string $schemaDfe = null,
        ?User $user = null,
    ): array {
        if ($doc->status !== 'NA_CAIXA') {
            throw ValidationException::withMessages(['status' => 'Só documentos na caixa podem receber XML completo.']);
        }

        $empresa = Empresa::query()->firstOrFail();
        $parsed = $this->nfeParser->parse($xml);
        if (! empty($parsed['resumo'])) {
            throw ValidationException::withMessages(['xml' => 'Ainda é um resumo — esperado XML completo com itens.']);
        }
        $chaveNova = preg_replace('/\D/', '', (string) ($parsed['chave'] ?? '')) ?: '';
        $chaveAntiga = preg_replace('/\D/', '', (string) $doc->chave) ?: '';
        if ($chaveNova && $chaveAntiga && $chaveNova !== $chaveAntiga) {
            throw ValidationException::withMessages(['chave' => 'Chave do XML completo diverge do documento.']);
        }

        $path = $doc->xml_path ?: ('entradas/'.$doc->codigo.'.xml');
        Storage::disk('local')->put($path, $xml);

        $destCnpj = Cnpj::onlyDigits((string) ($parsed['destinatario']['documento'] ?? '')) ?: Cnpj::onlyDigits($empresa->cnpj);
        $previewAnterior = is_array($doc->preview) ? $doc->preview : [];
        $preview = [
            'tipo' => $parsed['tipo'],
            'chave' => $parsed['chave'] ?: $doc->chave,
            'numero' => $parsed['numero'],
            'serie' => $parsed['serie'],
            'emitido_em' => $parsed['emitido_em'],
            'emitente' => $parsed['emitente'],
            'destinatario' => $parsed['destinatario'],
            'valor_total' => $parsed['valor_total'],
            'itens' => $parsed['itens'],
            'resumo' => false,
            'estoque' => [
                'auto' => false,
                'mensagem' => 'XML completo — confirme para gerar fornecedor/produto/estoque.',
            ],
        ];
        if (! empty($previewAnterior['manifestacao']) && is_array($previewAnterior['manifestacao'])) {
            $preview['manifestacao'] = $previewAnterior['manifestacao'];
        }
        if (! empty($previewAnterior['preparacao']) && is_array($previewAnterior['preparacao'])) {
            $preview['preparacao'] = $previewAnterior['preparacao'];
        }

        $doc->fill([
            'chave' => $parsed['chave'] ?: $doc->chave,
            'numero' => $parsed['numero'] ?: $doc->numero,
            'serie' => $parsed['serie'] ?: $doc->serie,
            'emitido_em' => $this->parseDate($parsed['emitido_em']) ?: $doc->emitido_em,
            'emitente_cnpj' => $parsed['emitente']['documento'] ?? $doc->emitente_cnpj,
            'emitente_nome' => $parsed['emitente']['nome'] ?? $doc->emitente_nome,
            'destinatario_cnpj' => $destCnpj ?: $doc->destinatario_cnpj,
            'valor_total' => $parsed['valor_total'] ?: $doc->valor_total,
            'xml_path' => $path,
            'preview' => $preview,
            'warnings' => $parsed['warnings'],
            'schema_dfe' => $schemaDfe ?: $doc->schema_dfe,
        ]);
        if ($user) {
            $doc->uploaded_by = $user->id;
        }
        $doc->save();

        return [
            'documento' => $doc->fresh(),
            'preview' => $preview,
            'warnings' => $parsed['warnings'],
        ];
    }

    private function nextCodigo(): string
    {
        return \App\Support\CodigoSequencia::next(
            'entrada',
            'NFE-IN-',
            5,
            fn () => \App\Support\CodigoSequencia::maxSufixo('documentos_entrada'),
        );
    }

    private function parseDate(?string $value): ?\Carbon\Carbon
    {
        if (! $value) {
            return null;
        }
        try {
            return \Carbon\Carbon::parse($value);
        } catch (\Throwable) {
            return null;
        }
    }
}
