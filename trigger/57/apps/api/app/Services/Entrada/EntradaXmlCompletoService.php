<?php

namespace App\Services\Entrada;

use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\User;
use App\Services\A1\CertificadoA1Service;
use App\Services\Dfe\DfeCaixaService;
use App\Services\Dfe\DfeDistribuicaoClient;
use App\Services\Fiscal\NfeChaveAcesso;
use App\Services\Fiscal\Sefaz\NfeManifestacaoDestinatarioService;
use Illuminate\Validation\ValidationException;

/**
 * Completa resNFe com XML completo: consChNFe → ciência 210210 → nova tentativa.
 */
final class EntradaXmlCompletoService
{
    public function __construct(
        private readonly EntradaXmlService $entradas,
        private readonly DfeDistribuicaoClient $dfeClient,
        private readonly CertificadoA1Service $a1,
        private readonly NfeManifestacaoDestinatarioService $manifestacao,
        private readonly DfeCaixaService $caixa,
    ) {}

    /**
     * @return array{documento: DocumentoEntrada, preview: array<string, mixed>, warnings: list<string>, mensagem: string}
     */
    public function completar(DocumentoEntrada $doc, Empresa $empresa, ?User $user = null): array
    {
        $chave = preg_replace('/\D/', '', (string) $doc->chave) ?: '';
        if (strlen($chave) !== 44) {
            throw ValidationException::withMessages(['chave' => 'Documento sem chave de 44 dígitos.']);
        }
        if ($doc->status !== 'NA_CAIXA') {
            throw ValidationException::withMessages(['status' => 'Só documentos na caixa podem receber XML completo.']);
        }

        $stage = strtolower((string) config('literp.stage', 'local'));
        $driver = strtolower((string) config('literp.dfe.driver', 'sefaz'));
        if ($stage === 'local' && $driver !== 'fake') {
            throw ValidationException::withMessages([
                'stage' => 'Buscar XML no fisco exige ERP_STAGE=homolog|production (ou DFE_DRIVER=fake). Em local use upload do XML completo.',
            ]);
        }

        $cooldown = $this->caixa->motivoCooldownConsumoIndevido();
        if ($cooldown !== null) {
            throw ValidationException::withMessages(['sync' => $cooldown]);
        }

        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';
        $cuf = NfeChaveAcesso::cuf((string) ($empresa->uf ?: 'MG'));
        $tpAmb = in_array($stage, ['production', 'prod', 'producao'], true) ? 1 : 2;

        $material = null;
        try {
            if ($driver === 'fake') {
                $material = ['path' => '', 'senha' => ''];
            } else {
                if (! $this->a1->aptoOperacional($empresa)) {
                    throw ValidationException::withMessages(['a1' => 'A1 apto obrigatório.']);
                }
                $material = $this->a1->materializar();
            }

            $primeiro = $this->consultarXmlCompleto($cnpj, $cuf, $chave, $material, $tpAmb);
            if ($primeiro['xml'] !== null) {
                return $this->gravar($doc, $primeiro['xml'], $primeiro['schema'], $user, 'XML completo gravado — pode conferir e confirmar.');
            }

            if ($primeiro['consumo_indevido']) {
                $this->caixa->marcarErro('SEFAZ consumo indevido (cStat 656) em buscar-xml.');
                throw ValidationException::withMessages([
                    'sync' => 'SEFAZ limitou consultas (656). Aguarde o cooldown antes de tentar de novo.',
                ]);
            }

            $ciencia = $this->manifestacao->cienciaDaOperacao($empresa, $chave, $material);
            $this->registrarCienciaNoPreview($doc, $ciencia);

            if (! $ciencia['ok']) {
                throw ValidationException::withMessages([
                    'xml' => 'Não foi possível registrar a ciência da operação no fisco'
                        .' (cStat '.($ciencia['c_stat'] ?? '—').' — '.$ciencia['mensagem'].').'
                        .' Envie o XML completo do fornecedor ou tente de novo em alguns minutos.',
                ]);
            }

            // AN costuma liberar o procNFe alguns segundos após a ciência.
            if ($driver !== 'fake') {
                usleep(2_500_000);
            }

            $segundo = $this->consultarXmlCompleto($cnpj, $cuf, $chave, $material, $tpAmb);
            if ($segundo['xml'] !== null) {
                return $this->gravar(
                    $doc,
                    $segundo['xml'],
                    $segundo['schema'],
                    $user,
                    'Ciência registrada e XML completo gravado — pode conferir e confirmar.',
                );
            }

            if ($segundo['consumo_indevido']) {
                $this->caixa->marcarErro('SEFAZ consumo indevido (cStat 656) em buscar-xml.');
                throw ValidationException::withMessages([
                    'sync' => 'SEFAZ limitou consultas (656). Aguarde o cooldown antes de tentar de novo.',
                ]);
            }

            throw ValidationException::withMessages([
                'xml' => 'Ciência da operação registrada'
                    .($ciencia['ja_registrado'] ? ' (já existia no fisco)' : '')
                    .', mas o XML completo ainda não foi liberado (cStat '.$segundo['c_stat'].').'
                    .' Aguarde 1–2 minutos e clique de novo em Buscar XML, ou envie o XML do fornecedor.',
            ]);
        } finally {
            $this->a1->liberar($material);
        }
    }

    /**
     * @param  array{path: string, senha: string}  $material
     * @return array{xml: ?string, schema: ?string, c_stat: string, x_motivo: string, consumo_indevido: bool}
     */
    private function consultarXmlCompleto(
        string $cnpj,
        string $cuf,
        string $chave,
        array $material,
        int $tpAmb,
    ): array {
        $ret = $this->dfeClient->consChNFe(
            $cnpj,
            $cuf,
            $chave,
            $material['path'],
            $material['senha'],
            $tpAmb,
        );

        $xml = null;
        $schema = null;
        foreach ($ret->documentos as $zip) {
            if (str_contains($zip->xml, '<infNFe')
                || str_contains(strtolower($zip->schema), 'procnfe')
            ) {
                $xml = $zip->xml;
                $schema = $zip->schema;
                break;
            }
        }

        return [
            'xml' => $xml,
            'schema' => $schema,
            'c_stat' => (string) $ret->cStat,
            'x_motivo' => (string) $ret->xMotivo,
            'consumo_indevido' => method_exists($ret, 'consumoIndevido') && $ret->consumoIndevido(),
        ];
    }

    /**
     * @param  array{ok: bool, c_stat: ?string, mensagem: string, protocolo: ?string, ja_registrado: bool}  $ciencia
     */
    private function registrarCienciaNoPreview(DocumentoEntrada $doc, array $ciencia): void
    {
        $preview = is_array($doc->preview) ? $doc->preview : [];
        $preview['manifestacao'] = [
            'tipo' => NfeManifestacaoDestinatarioService::TP_CIENCIA,
            'label' => 'Ciência da Operação',
            'em' => now()->toIso8601String(),
            'c_stat' => $ciencia['c_stat'],
            'mensagem' => $ciencia['mensagem'],
            'protocolo' => $ciencia['protocolo'],
            'ja_registrado' => $ciencia['ja_registrado'],
            'ok' => $ciencia['ok'],
        ];
        $doc->preview = $preview;
        $doc->save();
    }

    /**
     * @return array{documento: DocumentoEntrada, preview: array<string, mixed>, warnings: list<string>, mensagem: string}
     */
    private function gravar(
        DocumentoEntrada $doc,
        string $xml,
        ?string $schema,
        ?User $user,
        string $mensagem,
    ): array {
        $ingest = $this->entradas->substituirXmlCompleto($doc->fresh() ?? $doc, $xml, $schema, $user);

        return [
            'documento' => $ingest['documento'],
            'preview' => $ingest['preview'],
            'warnings' => $ingest['warnings'],
            'mensagem' => $mensagem,
        ];
    }
}
