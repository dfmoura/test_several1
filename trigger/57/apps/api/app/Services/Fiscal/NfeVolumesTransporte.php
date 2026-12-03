<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\Venda;

/**
 * Grupo transp/vol da NF-e / DANFE — espelho lite do trigger/43.
 *
 * qVol = caixas · esp = espécie · marca = emitente (curta, sem quebra) ·
 * nVol = numeração · pesoL/pesoB = cálculo de expedição.
 */
final class NfeVolumesTransporte
{
    /** xMarca no layout DANFE (célula ~16%) — evita quebra de linha. */
    public const MARCA_DANFE_MAX = 20;

    /** Schema NF-e xMarca. */
    public const MARCA_XML_MAX = 60;

    public function __construct(
        private readonly NfePesoExpedicao $peso,
    ) {}

    /**
     * @return array{
     *     quantidade: string,
     *     especie: string,
     *     marca: ?string,
     *     numeracao: string,
     *     peso_liquido: ?string,
     *     peso_bruto: ?string
     * }|null
     */
    public function paraVenda(?Empresa $empresa, ?Venda $venda): ?array
    {
        if (! $venda) {
            return null;
        }
        $venda->loadMissing('itens.volumesVinculo.volume');

        $nCaixas = (int) ($venda->n_caixas ?: 0);
        if ($nCaixas < 1) {
            $nRolos = 0;
            foreach ($venda->itens as $item) {
                $nRolos += $item->volumesVinculo->count();
            }
            if ($nRolos < 1) {
                return null;
            }
            $por = (int) ($venda->rolos_por_caixa ?: 10);
            if ($por < 1) {
                $por = 10;
            }
            $nCaixas = (int) ceil($nRolos / $por);
        }
        if ($nCaixas < 1) {
            return null;
        }

        $especie = strtoupper(trim((string) ($venda->especie_volume ?: 'CAIXA'))) ?: 'CAIXA';
        $pesos = $this->peso->daVenda($venda, $nCaixas);

        return [
            'quantidade' => (string) $nCaixas,
            'especie' => $especie,
            'marca' => $this->marca($empresa),
            'numeracao' => NfeVolumeNumeracao::nVol([], $nCaixas),
            'peso_liquido' => $pesos['peso_liquido'],
            'peso_bruto' => $pesos['peso_bruto'],
        ];
    }

    private function marca(?Empresa $empresa): ?string
    {
        if (! $empresa) {
            return null;
        }
        $marca = trim((string) ($empresa->nome_fantasia ?: $empresa->razao_social));
        if ($marca === '') {
            return null;
        }
        // Prefere fantasia; corta para caber na célula DANFE sem quebra.
        if (mb_strlen($marca) > self::MARCA_DANFE_MAX) {
            $marca = mb_substr($marca, 0, self::MARCA_DANFE_MAX);
            $corte = mb_strrpos($marca, ' ');
            if ($corte !== false && $corte >= 8) {
                $marca = mb_substr($marca, 0, $corte);
            }
            $marca = rtrim($marca, " \t&-–/,.;:");
        }

        return $marca !== '' ? $marca : null;
    }
}
