<?php

namespace App\Services\Fiscal;

use App\Support\PadraoDecimal;

/**
 * IBS/CBS ano-teste 2026 (LC 214): UF 0,1% · município 0% · CBS 0,9%.
 * Não entra em vNF. Em 2025/2026 também não entra em vItem/vNFTot (NT 2025.002 VB01-10).
 */
final class NfeIbsCbs
{
    public const ALIQUOTA_UF = '0.1000';

    public const ALIQUOTA_MUN = '0.0000';

    public const ALIQUOTA_CBS = '0.9000';

    /**
     * @return array{vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string, p_uf: string, p_mun: string, p_cbs: string}
     */
    public static function calcular(string $base, mixed $aliquotaCbs = null): array
    {
        $vBc = PadraoDecimal::roundHalfUp($base, PadraoDecimal::SCALE_MONEY);
        $pCbs = self::aliquota($aliquotaCbs, self::ALIQUOTA_CBS);
        $vUf = self::parcela($vBc, self::ALIQUOTA_UF);
        $vMun = self::parcela($vBc, self::ALIQUOTA_MUN);
        $vCbs = self::parcela($vBc, $pCbs);
        $vIbs = PadraoDecimal::roundHalfUp(bcadd($vUf, $vMun, 8), PadraoDecimal::SCALE_MONEY);

        return [
            'vbc' => $vBc,
            'vuf' => $vUf,
            'vmun' => $vMun,
            'vibs' => $vIbs,
            'vcbs' => $vCbs,
            'p_uf' => self::ALIQUOTA_UF,
            'p_mun' => self::ALIQUOTA_MUN,
            'p_cbs' => $pCbs,
        ];
    }

    /**
     * Valor total do item (vItem) — NT 2025.002 VB01-10.
     * Em 2025 e 2026 não soma vIBS/vCBS/vIS; a partir de 2027 soma IBS+CBS.
     *
     * @param  string  $base  vProd − vDesc (− demais deduções já aplicadas)
     */
    public static function vItem(
        string $base,
        string $vIbs,
        string $vCbs,
        ?\DateTimeInterface $dhEmi = null,
    ): string {
        $base = PadraoDecimal::roundHalfUp($base, PadraoDecimal::SCALE_MONEY);
        if (self::anoTransicao((int) ($dhEmi ?? now('America/Sao_Paulo'))->format('Y'))) {
            return $base;
        }

        return PadraoDecimal::roundHalfUp(
            bcadd($base, bcadd($vIbs, $vCbs, 8), 8),
            PadraoDecimal::SCALE_MONEY
        );
    }

    /** Ano em que IBS/CBS ainda não compõem vItem/vNFTot. */
    public static function anoTransicao(int $ano): bool
    {
        return $ano <= 2026;
    }

    private static function aliquota(mixed $valor, string $padrao): string
    {
        $n = preg_replace('/[^\d.]/', '', str_replace(',', '.', (string) $valor)) ?: '';
        if ($n === '' || (float) $n <= 0) {
            return $padrao;
        }

        return PadraoDecimal::roundHalfUp($n, 4);
    }

    private static function parcela(string $base, string $percentual): string
    {
        return PadraoDecimal::roundHalfUp(
            bcdiv(bcmul($base, $percentual, 8), '100', 8),
            PadraoDecimal::SCALE_MONEY
        );
    }
}
