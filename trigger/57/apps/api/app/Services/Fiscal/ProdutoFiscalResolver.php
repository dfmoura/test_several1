<?php

namespace App\Services\Fiscal;

use App\Models\Produto;
use App\Models\SetupFiscal;

/**
 * Resolve tributação de saída: SKU (exceção) → setup fiscal vigente → fallback CRT 1/4.
 * Simples/MEI: CSOSN 102 · PIS/COFINS 07 (NT).
 * CRT 2: CST ICMS · PIS/COFINS 07. CRT 3: CST + alíquotas do setup/SKU. Sem alíquota inventada.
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
     *   aliquota_cofins: string,
     *   cst_cbs: ?string,
     *   cclass_trib: ?string,
     *   aliquota_cbs: ?string,
     *   c_ativ_sn: ?string,
     *   aliquota_ibs_sn: ?string,
     *   aliquota_cbs_sn: ?string,
     *   incluir_ipi: bool,
     *   ipi_modo: string,
     *   cst_ipi: ?string,
     *   c_enq: ?string,
     *   aliquota_ipi: string
     * }
     */
    public static function resolverSaida(?Produto $produto, int $crt, string $ufEmp, string $ufDest): array
    {
        $ufEmp = strtoupper(trim($ufEmp));
        $ufDest = strtoupper(trim($ufDest));
        $interestadual = $ufEmp !== '' && $ufDest !== '' && $ufEmp !== $ufDest;
        $setup = self::setupPara($crt);

        $cfopCad = preg_replace('/\D/', '', (string) ($produto?->cfop_saida_padrao ?? '')) ?: '';
        if (strlen($cfopCad) === 4) {
            $cfop = self::ajustarCfopPorUf($cfopCad, $interestadual);
        } else {
            $cfopSetup = $interestadual
                ? (string) ($setup?->cfop_interestadual ?? '')
                : (string) ($setup?->cfop_interna ?? '');
            $cfopSetup = preg_replace('/\D/', '', $cfopSetup) ?: '';
            if (strlen($cfopSetup) === 4) {
                $cfop = self::ajustarCfopPorUf($cfopSetup, $interestadual);
            } else {
                $cfop = $interestadual ? self::CFOP_INTERESTADUAL : self::CFOP_INTERNA;
            }
        }

        // MOC: CSOSN só CRT 1 (Simples) e 4 (MEI). CRT 2 (sublimite) e 3 usam CST.
        $usaCsosn = in_array($crt, [1, 4], true);
        $csosn = null;
        $cstIcms = null;
        if ($usaCsosn) {
            $csosn = preg_replace('/\D/', '', (string) ($produto?->csosn ?? '')) ?: '';
            if ($csosn === '') {
                $csosn = preg_replace('/\D/', '', (string) ($setup?->csosn ?? '')) ?: self::CSOSN_DEFAULT;
            }
            if (! in_array($csosn, SetupFiscalService::CSOSN_PERMITIDOS, true)) {
                $csosn = self::CSOSN_DEFAULT;
            }
            $cstPisDefault = self::CST_PIS_SIMPLES;
            $cstCofinsDefault = self::CST_COFINS_SIMPLES;
        } else {
            $cstIcms = preg_replace('/\D/', '', (string) ($produto?->cst_icms ?? '')) ?: '';
            if ($cstIcms === '') {
                $cstIcms = preg_replace('/\D/', '', (string) ($setup?->cst_icms ?? '')) ?: self::CST_ICMS_DEFAULT;
            }
            $cstIcms = str_pad(substr($cstIcms, 0, 2), 2, '0', STR_PAD_LEFT);
            if ($crt === 2) {
                $cstPisDefault = self::CST_PIS_SIMPLES;
                $cstCofinsDefault = self::CST_COFINS_SIMPLES;
            } else {
                $cstPisDefault = preg_replace('/\D/', '', (string) ($setup?->cst_pis ?? '')) ?: self::CST_PIS_NORMAL;
                $cstCofinsDefault = preg_replace('/\D/', '', (string) ($setup?->cst_cofins ?? '')) ?: self::CST_COFINS_NORMAL;
                $cstPisDefault = str_pad(substr($cstPisDefault, 0, 2), 2, '0', STR_PAD_LEFT);
                $cstCofinsDefault = str_pad(substr($cstCofinsDefault, 0, 2), 2, '0', STR_PAD_LEFT);
            }
        }

        $cstPis = preg_replace('/\D/', '', (string) ($produto?->cst_pis ?? '')) ?: $cstPisDefault;
        $cstPis = str_pad(substr($cstPis, 0, 2), 2, '0', STR_PAD_LEFT);
        $cstCofins = preg_replace('/\D/', '', (string) ($produto?->cst_cofins ?? '')) ?: $cstCofinsDefault;
        $cstCofins = str_pad(substr($cstCofins, 0, 2), 2, '0', STR_PAD_LEFT);

        $ncm = preg_replace('/\D/', '', (string) ($produto?->ncm ?? '')) ?: '';
        $ncm = $ncm !== '' ? str_pad(substr($ncm, 0, 8), 8, '0', STR_PAD_LEFT) : '';

        $cest = preg_replace('/\D/', '', (string) ($produto?->cest ?? '')) ?: '';
        $gtinDigits = preg_replace('/\D/', '', (string) ($produto?->gtin ?? '')) ?: '';

        $aliqIcmsSetup = $interestadual
            ? ($setup?->aliquota_icms_interestadual)
            : ($setup?->aliquota_icms_interna);
        $pisNt = $usaCsosn || $crt === 2 || self::pisCofinsUsaNt($cstPis);
        $cofinsNt = $usaCsosn || $crt === 2 || self::pisCofinsUsaNt($cstCofins);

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
            'aliquota_icms' => self::aliquotaOu($produto?->aliquota_icms ?? null, $usaCsosn ? '0.0000' : self::aliquotaOu($aliqIcmsSetup, '0.0000')),
            'aliquota_pis' => self::aliquotaOu($produto?->aliquota_pis ?? null, $pisNt ? '0.0000' : self::aliquotaOu($setup?->aliquota_pis, '0.0000')),
            'aliquota_cofins' => self::aliquotaOu($produto?->aliquota_cofins ?? null, $cofinsNt ? '0.0000' : self::aliquotaOu($setup?->aliquota_cofins, '0.0000')),
            'cst_cbs' => $produto?->cst_cbs ?: ($setup?->cst_cbs),
            'cclass_trib' => $produto?->cclass_trib ?: ($setup?->cclass_trib),
            'aliquota_cbs' => $produto?->aliquota_cbs !== null && $produto?->aliquota_cbs !== ''
                ? (string) $produto->aliquota_cbs
                : ($setup?->aliquota_cbs !== null ? (string) $setup->aliquota_cbs : null),
            'c_ativ_sn' => $setup?->c_ativ_sn !== null && $setup?->c_ativ_sn !== ''
                ? str_pad(substr(preg_replace('/\D/', '', (string) $setup->c_ativ_sn) ?: '', 0, 2), 2, '0', STR_PAD_LEFT)
                : null,
            'aliquota_ibs_sn' => $setup?->aliquota_ibs_sn !== null && $setup?->aliquota_ibs_sn !== ''
                ? (string) $setup->aliquota_ibs_sn
                : null,
            'aliquota_cbs_sn' => $setup?->aliquota_cbs_sn !== null && $setup?->aliquota_cbs_sn !== ''
                ? (string) $setup->aliquota_cbs_sn
                : null,
            'incluir_ipi' => $crt === 3,
            'ipi_modo' => (string) ($setup?->ipi_modo ?: 'nao_tributado'),
            'cst_ipi' => self::cst2($setup?->cst_ipi),
            'c_enq' => self::digits($setup?->c_enq, 3),
            'aliquota_ipi' => self::aliquotaOu($setup?->aliquota_ipi, '0.0000'),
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

    private static function setupPara(int $crt): ?SetupFiscal
    {
        try {
            $setup = app(SetupFiscalService::class)->vigente();
        } catch (\Throwable) {
            return null;
        }
        if (! $setup || (int) $setup->crt !== $crt) {
            return null;
        }

        return $setup;
    }

    private static function cst2(mixed $v): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($v ?? '')) ?: '';
        if ($d === '') {
            return null;
        }

        return str_pad(substr($d, 0, 2), 2, '0', STR_PAD_LEFT);
    }

    private static function digits(mixed $v, int $len): ?string
    {
        $d = preg_replace('/\D/', '', (string) ($v ?? '')) ?: '';
        if ($d === '') {
            return null;
        }

        return str_pad(substr($d, 0, $len), $len, '0', STR_PAD_LEFT);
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
