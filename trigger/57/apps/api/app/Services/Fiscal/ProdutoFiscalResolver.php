<?php

namespace App\Services\Fiscal;

use App\Models\Produto;

/**
 * Resolve tributação de saída a partir do SKU + CRT da empresa.
 * Simples/MEI: CSOSN 102 · PIS/COFINS 07 (NT).
 * CRT 2/3: CST ICMS 00 · PIS/COFINS 01 · alíquotas do SKU ou defaults (NF lab 6881).
 */
final class ProdutoFiscalResolver
{
    public const CSOSN_DEFAULT = '102';

    public const CST_ICMS_DEFAULT = '00';

    public const CST_PIS_SIMPLES = '07';

    public const CST_COFINS_SIMPLES = '07';

    public const CST_PIS_NORMAL = '01';

    public const CST_COFINS_NORMAL = '01';

    /** @deprecated Use CST_PIS_SIMPLES — mantido para compat. */
    public const CST_PIS_DEFAULT = self::CST_PIS_SIMPLES;

    /** @deprecated Use CST_COFINS_SIMPLES — mantido para compat. */
    public const CST_COFINS_DEFAULT = self::CST_COFINS_SIMPLES;

    public const CFOP_INTERNA = '5102';

    public const CFOP_INTERESTADUAL = '6102';

    /**
     * @return array{
     *   cfop: string,
     *   csosn: ?string,
     *   cst_icms: ?string,
     *   cst_pis: string,
     *   cst_cofins: string,
     *   origem: int,
     *   ncm: string,
     *   cest: ?string,
     *   gtin: string,
     *   usa_csosn: bool,
     *   aliquota_icms: string,
     *   aliquota_pis: string,
     *   aliquota_cofins: string
     * }
     */
    public static function resolverSaida(?Produto $produto, int $crt, string $ufEmp, string $ufDest): array
    {
        $ufEmp = strtoupper(trim($ufEmp));
        $ufDest = strtoupper(trim($ufDest));
        $interestadual = $ufEmp !== '' && $ufDest !== '' && $ufEmp !== $ufDest;

        $cfopCad = preg_replace('/\D/', '', (string) ($produto?->cfop_saida_padrao ?? '')) ?: '';
        if (strlen($cfopCad) === 4) {
            $cfop = self::ajustarCfopPorUf($cfopCad, $interestadual);
        } else {
            $cfop = $interestadual ? self::CFOP_INTERESTADUAL : self::CFOP_INTERNA;
        }

        // MOC: CSOSN só CRT 1 (Simples) e 4 (MEI). CRT 2 (sublimite) e 3 usam CST.
        $usaCsosn = in_array($crt, [1, 4], true);
        $csosn = null;
        $cstIcms = null;
        if ($usaCsosn) {
            $csosn = preg_replace('/\D/', '', (string) ($produto?->csosn ?? '')) ?: self::CSOSN_DEFAULT;
            if (! in_array($csosn, ['102', '103', '300', '400'], true)) {
                $csosn = self::CSOSN_DEFAULT;
            }
            $cstPisDefault = self::CST_PIS_SIMPLES;
            $cstCofinsDefault = self::CST_COFINS_SIMPLES;
        } else {
            $cstIcms = preg_replace('/\D/', '', (string) ($produto?->cst_icms ?? '')) ?: self::CST_ICMS_DEFAULT;
            $cstIcms = str_pad(substr($cstIcms, 0, 2), 2, '0', STR_PAD_LEFT);
            $cstPisDefault = self::CST_PIS_NORMAL;
            $cstCofinsDefault = self::CST_COFINS_NORMAL;
        }

        $cstPis = preg_replace('/\D/', '', (string) ($produto?->cst_pis ?? '')) ?: $cstPisDefault;
        $cstPis = str_pad(substr($cstPis, 0, 2), 2, '0', STR_PAD_LEFT);
        $cstCofins = preg_replace('/\D/', '', (string) ($produto?->cst_cofins ?? '')) ?: $cstCofinsDefault;
        $cstCofins = str_pad(substr($cstCofins, 0, 2), 2, '0', STR_PAD_LEFT);

        $ncm = preg_replace('/\D/', '', (string) ($produto?->ncm ?? '')) ?: '';
        $ncm = $ncm !== '' ? str_pad(substr($ncm, 0, 8), 8, '0', STR_PAD_LEFT) : '';

        $cest = preg_replace('/\D/', '', (string) ($produto?->cest ?? '')) ?: '';
        $gtinDigits = preg_replace('/\D/', '', (string) ($produto?->gtin ?? '')) ?: '';

        $cfg = config('literp.nfe.tributacao_saida', []);
        $aliqIcmsCfg = $interestadual
            ? (string) ($cfg['aliquota_icms_interestadual'] ?? '12.0000')
            : (string) ($cfg['aliquota_icms_interna'] ?? '12.0000');
        $aliqPisCfg = (string) ($cfg['aliquota_pis'] ?? '1.6500');
        $aliqCofinsCfg = (string) ($cfg['aliquota_cofins'] ?? '7.6500');

        return [
            'cfop' => $cfop,
            'csosn' => $csosn,
            'cst_icms' => $cstIcms,
            'cst_pis' => $cstPis,
            'cst_cofins' => $cstCofins,
            'origem' => (int) ($produto?->origem ?? 0),
            'ncm' => $ncm,
            'cest' => $cest !== '' ? $cest : null,
            'gtin' => $gtinDigits !== '' ? $gtinDigits : 'SEM GTIN',
            'usa_csosn' => $usaCsosn,
            'aliquota_icms' => self::aliquotaOu($produto?->aliquota_icms ?? null, $usaCsosn ? '0.0000' : $aliqIcmsCfg),
            'aliquota_pis' => self::aliquotaOu($produto?->aliquota_pis ?? null, $usaCsosn ? '0.0000' : $aliqPisCfg),
            'aliquota_cofins' => self::aliquotaOu($produto?->aliquota_cofins ?? null, $usaCsosn ? '0.0000' : $aliqCofinsCfg),
        ];
    }

    public static function ajustarCfopPorUf(string $cfop4, bool $interestadual): string
    {
        $cfop4 = str_pad(substr($cfop4, 0, 4), 4, '0', STR_PAD_LEFT);
        $first = $cfop4[0];
        if ($interestadual && $first === '5') {
            return '6'.substr($cfop4, 1);
        }
        if (! $interestadual && $first === '6') {
            return '5'.substr($cfop4, 1);
        }

        return $cfop4;
    }

    /** CST PIS/COFINS que usam grupo NT (não tributado). */
    public static function pisCofinsUsaNt(string $cst): bool
    {
        return in_array($cst, ['04', '05', '06', '07', '08', '09'], true);
    }

    private static function aliquotaOu(mixed $cadastro, string $padrao): string
    {
        if ($cadastro === null || $cadastro === '') {
            return number_format((float) $padrao, 4, '.', '');
        }
        if (! is_numeric($cadastro)) {
            return number_format((float) $padrao, 4, '.', '');
        }

        return number_format((float) $cadastro, 4, '.', '');
    }
}
