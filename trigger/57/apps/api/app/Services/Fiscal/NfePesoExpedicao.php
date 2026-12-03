<?php

namespace App\Services\Fiscal;

use App\Models\Venda;

/**
 * Peso do volume na NF-e de saída (kg, 3 casas) — lite do trigger/43.
 *
 * LITERP é revenda de rolos (sem m²/OP). Cálculo:
 *   líquido = (Σ etiquetas / 1000) × GRAMAS_POR_MIL / 1000
 *   tara    = n_rolos × TUBETE_KG + n_caixas × CAIXA_KG
 *   bruto   = líquido + tara
 *
 * Sem etiquetas/rolos → sem peso (tara sozinha não vira pesoL/pesoB).
 */
final class NfePesoExpedicao
{
    /** g por mil etiquetas (material líquido padrão). */
    public const GRAMAS_POR_MIL = '500';

    /** kg por tubete/rolo. */
    public const TUBETE_KG = '0.040';

    /** kg por caixa vazia. */
    public const CAIXA_KG = '0.250';

    /**
     * @return array{peso_liquido: ?string, peso_bruto: ?string}
     */
    public function daVenda(?Venda $venda, int $nCaixas): array
    {
        if (! $venda) {
            return ['peso_liquido' => null, 'peso_bruto' => null];
        }
        $venda->loadMissing('itens.volumesVinculo.volume');

        $etiquetas = '0';
        $nRolos = 0;
        foreach ($venda->itens as $item) {
            foreach ($item->volumesVinculo as $link) {
                $nRolos++;
                $q = (string) ($link->volume?->qtde ?? $link->qtde ?? '0');
                if (bccomp($q, '0', 6) > 0) {
                    $etiquetas = bcadd($etiquetas, $q, 6);
                }
            }
            if ($item->volumesVinculo->isEmpty() && bccomp((string) $item->qtde, '0', 6) > 0) {
                // Venda flat: qtde da linha = etiquetas.
                $etiquetas = bcadd($etiquetas, (string) $item->qtde, 6);
            }
        }

        if (bccomp($etiquetas, '0', 6) <= 0) {
            return ['peso_liquido' => null, 'peso_bruto' => null];
        }

        // líquido kg = etiquetas × (g/mil) / 1_000_000
        $liquido = bcdiv(
            bcmul($etiquetas, self::GRAMAS_POR_MIL, 8),
            '1000000',
            8
        );
        if (bccomp($liquido, '0', 8) <= 0) {
            return ['peso_liquido' => null, 'peso_bruto' => null];
        }

        $tara = '0';
        if ($nRolos > 0) {
            $tara = bcadd($tara, bcmul((string) $nRolos, self::TUBETE_KG, 8), 8);
        }
        if ($nCaixas > 0) {
            $tara = bcadd($tara, bcmul((string) $nCaixas, self::CAIXA_KG, 8), 8);
        }

        return [
            'peso_liquido' => $this->formatarKg($liquido),
            'peso_bruto' => $this->formatarKg(bcadd($liquido, $tara, 8)),
        ];
    }

    private function formatarKg(string $kg): ?string
    {
        if (bccomp($kg, '0', 6) <= 0) {
            return null;
        }
        $fmt = number_format((float) $kg, 3, '.', '');
        // Evita 0.000 por arredondamento.
        if (bccomp($fmt, '0', 3) <= 0) {
            return null;
        }

        return $fmt;
    }
}
