<?php

namespace App\Services\Dfe;

use App\Models\Empresa;

/**
 * Local: nunca chama SEFAZ/AN (padrão 43).
 * Alimenta a caixa a partir de `storage/app/dfe-inbox` com XMLs
 * cujo destinatário = CNPJ da empresa (lab = “notas contra o CNPJ”).
 */
final class LocalDfeDistribuicaoAdapter implements DfeDistribuicaoPort
{
    public function distPorNsu(Empresa $empresa, int $ultNsu): array
    {
        $pasta = (string) config('literp.dfe_import_pasta', storage_path('app/dfe-inbox'));
        $cnpjEmpresa = preg_replace('/\D+/', '', (string) $empresa->cnpj) ?: '';

        if ($cnpjEmpresa === '' || ! is_dir($pasta)) {
            return $this->vazio(
                $ultNsu,
                $cnpjEmpresa === ''
                    ? 'Empresa sem CNPJ — não há como filtrar destinadas.'
                    : 'Pasta lab DF-e inexistente: '.$pasta
            );
        }

        $files = glob(rtrim($pasta, '/').'/*.xml') ?: [];
        sort($files);

        $documentos = [];
        $maxNsu = $ultNsu;
        $ignoradosDest = 0;

        foreach ($files as $i => $file) {
            $nsu = $i + 1;
            if ($nsu <= $ultNsu) {
                continue;
            }

            $xml = file_get_contents($file);
            if ($xml === false || trim($xml) === '') {
                continue;
            }

            $dest = $this->destinatarioCnpj($xml);
            if ($dest === null || $dest !== $cnpjEmpresa) {
                $ignoradosDest++;

                continue;
            }

            $documentos[] = [
                'nsu' => $nsu,
                'schema' => 'resNFe-lab',
                'xml' => $xml,
            ];
            $maxNsu = max($maxNsu, $nsu);
        }

        $qtde = count($documentos);
        $msg = $qtde > 0
            ? "Local lab: {$qtde} XML(s) em dfe-inbox destinados ao CNPJ (sem SEFAZ)."
            : ($ultNsu > 0
                ? 'Local lab: nenhum XML novo na pasta (NSU já aplicado). Sem SEFAZ.'
                : 'Local lab: pasta dfe-inbox sem XML destinado ao CNPJ. Sem SEFAZ.');

        if ($ignoradosDest > 0 && $qtde === 0 && $ultNsu === 0) {
            $msg .= " ({$ignoradosDest} XML(s) com destinatário diferente.)";
        }

        return [
            'ambiente' => 'local',
            'chamado' => false,
            'mensagem' => $msg,
            'ult_nsu' => $qtde > 0 ? $maxNsu : $ultNsu,
            'max_nsu' => max($maxNsu, $ultNsu),
            'documentos' => $documentos,
        ];
    }

    /**
     * @return array{
     *   ambiente: string,
     *   chamado: bool,
     *   mensagem: string,
     *   ult_nsu: int,
     *   max_nsu: int,
     *   documentos: list<array{nsu: int, schema: string, xml: string}>
     * }
     */
    private function vazio(int $ultNsu, string $mensagem): array
    {
        return [
            'ambiente' => 'local',
            'chamado' => false,
            'mensagem' => $mensagem,
            'ult_nsu' => $ultNsu,
            'max_nsu' => $ultNsu,
            'documentos' => [],
        ];
    }

    private function destinatarioCnpj(string $xml): ?string
    {
        if (preg_match('/<dest\b[^>]*>.*?<(?:CNPJ|CPF)>(\d{11,14})<\/(?:CNPJ|CPF)>/s', $xml, $m)) {
            return $m[1];
        }

        return null;
    }
}
