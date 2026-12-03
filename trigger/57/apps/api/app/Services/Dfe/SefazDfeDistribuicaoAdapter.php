<?php

namespace App\Services\Dfe;

use App\Models\Empresa;
use App\Services\A1\CertificadoA1Service;
use App\Services\Fiscal\NfeChaveAcesso;
use RuntimeException;

/**
 * Homolog/prod: consulta AN com A1 (distNSU) e tenta completar resNFe via consChNFe.
 */
final class SefazDfeDistribuicaoAdapter implements DfeDistribuicaoPort
{
    public function __construct(
        private readonly DfeDistribuicaoClient $client,
        private readonly CertificadoA1Service $a1,
    ) {}

    public function distPorNsu(Empresa $empresa, int $ultNsu): array
    {
        $cnpj = preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';
        if (strlen($cnpj) !== 14) {
            throw new RuntimeException('Empresa sem CNPJ válido para DF-e.');
        }

        $stage = strtolower((string) config('literp.stage', 'local'));
        $tpAmb = in_array($stage, ['production', 'prod', 'producao'], true) ? 1 : 2;
        $cuf = NfeChaveAcesso::cuf((string) ($empresa->uf ?: 'MG'));
        $ult = str_pad((string) max(0, $ultNsu), 15, '0', STR_PAD_LEFT);

        $material = null;
        try {
            $driver = strtolower((string) config('literp.dfe.driver', 'sefaz'));
            if ($driver === 'fake') {
                $material = ['path' => '', 'senha' => ''];
            } else {
                $material = $this->a1->materializar();
            }

            $resultado = $this->client->distNsu(
                $cnpj,
                $cuf,
                $ult,
                $material['path'],
                $material['senha'],
                $tpAmb,
            );

            if ($resultado->consumoIndevido()) {
                throw new RuntimeException(
                    'SEFAZ: consumo indevido (cStat 656). Aguarde alguns minutos antes de atualizar de novo.'
                );
            }
            if ($resultado->rejeitado()) {
                throw new RuntimeException(
                    'DF-e rejeitado: '.$resultado->cStat.' — '.$resultado->xMotivo
                );
            }

            $docs = [];
            foreach ($resultado->documentos as $zip) {
                $xml = $zip->xml;
                $schema = $zip->schema;
                if ($this->pareceResumo($schema, $xml)) {
                    $completo = $this->tentarCompletar($cnpj, $cuf, $xml, $material, $tpAmb);
                    if ($completo !== null) {
                        $xml = $completo['xml'];
                        $schema = $completo['schema'];
                    }
                }
                $docs[] = [
                    'nsu' => (int) ltrim($zip->nsu, '0') ?: (int) $zip->nsu,
                    'schema' => $schema,
                    'xml' => $xml,
                ];
            }

            $ultOut = (int) ltrim($resultado->ultNsu, '0');
            $maxOut = (int) ltrim($resultado->maxNsu, '0');

            return [
                'ambiente' => $tpAmb === 1 ? 'production' : 'homolog',
                'chamado' => true,
                'mensagem' => trim($resultado->cStat.' — '.$resultado->xMotivo),
                'ult_nsu' => $ultOut > 0 ? $ultOut : $ultNsu,
                'max_nsu' => max($maxOut, $ultOut, $ultNsu),
                'documentos' => $docs,
            ];
        } finally {
            $this->a1->liberar($material);
        }
    }

    /**
     * @param  array{path: string, senha: string}|null  $material
     * @return array{xml: string, schema: string}|null
     */
    private function tentarCompletar(
        string $cnpj,
        string $cuf,
        string $resumoXml,
        ?array $material,
        int $tpAmb,
    ): ?array {
        if (! $material) {
            return null;
        }
        if (! preg_match('/<chNFe>(\d{44})<\/chNFe>/', $resumoXml, $m)) {
            return null;
        }
        try {
            $ret = $this->client->consChNFe(
                $cnpj,
                $cuf,
                $m[1],
                $material['path'],
                $material['senha'],
                $tpAmb,
            );
            foreach ($ret->documentos as $zip) {
                if (str_contains(strtolower($zip->schema), 'procnfe')
                    || str_contains($zip->xml, '<infNFe')
                ) {
                    return ['xml' => $zip->xml, 'schema' => $zip->schema];
                }
            }
        } catch (\Throwable) {
            return null;
        }

        return null;
    }

    private function pareceResumo(string $schema, string $xml): bool
    {
        $s = strtolower($schema);

        return str_contains($s, 'resnfe') || str_contains($xml, '<resNFe');
    }
}
