<?php

namespace App\Services\Fiscal;

use App\Models\Produto;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Imposto de item NF-e saída (lite): ICMS + IPI (CRT 3) + PIS/COFINS + IBS/CBS.
 * Simples/MEI (CSOSN) permanece sem débito ICMS; CRT 2/3 calcula alíquotas.
 * IPI tributado não entra nesta onda: vIPI > 0 é recusado até o FAT alinhar.
 */
final class NfeImpostoSaida
{
    /**
     * @param  array{
     *   origem: int,
     *   usa_csosn: bool,
     *   csosn: ?string,
     *   cst_icms: ?string,
     *   cst_pis: string,
     *   cst_cofins: string,
     *   aliquota_icms: string,
     *   aliquota_pis: string,
     *   aliquota_cofins: string
     * }  $fiscal
     * @return array{
     *   xml: string,
     *   v_bc_icms: string,
     *   v_icms: string,
     *   v_pis: string,
     *   v_cofins: string,
     *   v_ipi: string,
     *   p_icms: string,
     *   p_ipi: string,
     *   ibs: array{vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string}
     * }
     */
    public static function montar(
        array $fiscal,
        Produto $produto,
        string $vProd,
        bool $incluirIbscbs,
        ?Carbon $quando = null,
        ?string $modoIbscbs = null,
        ?string $baseIbscbs = null,
    ): array {
        $origem = (int) $fiscal['origem'];
        $icms = self::blocoIcms($fiscal, $origem, $vProd);
        $ipi = self::blocoIpi($fiscal, $vProd);
        $pis = self::blocoPisCofins('PIS', (string) $fiscal['cst_pis'], $vProd, (string) $fiscal['aliquota_pis']);
        $cofins = self::blocoPisCofins('COFINS', (string) $fiscal['cst_cofins'], $vProd, (string) $fiscal['aliquota_cofins']);
        $modo = $modoIbscbs ?? ($incluirIbscbs ? 'regular' : 'nenhum');
        $base = $baseIbscbs ?? $vProd;
        $ibs = match ($modo) {
            'regular' => self::ibsCbsItem($produto, $base, $fiscal, $quando),
            'simples_sn' => self::ibsCbsSimplesItem($produto, $base, $fiscal, $quando),
            default => ['xml' => '', 'vbc' => '0.00', 'vuf' => '0.00', 'vmun' => '0.00', 'vibs' => '0.00', 'vcbs' => '0.00'],
        };

        return [
            'xml' => '<imposto>'.$icms['xml'].$ipi['xml'].$pis['xml'].$cofins['xml'].$ibs['xml'].'</imposto>',
            'v_bc_icms' => $icms['v_bc'],
            'v_icms' => $icms['v_icms'],
            'v_pis' => $pis['v'],
            'v_cofins' => $cofins['v'],
            'v_ipi' => $ipi['v_ipi'],
            'p_icms' => $icms['p'],
            'p_ipi' => $ipi['p_ipi'],
            'ibs' => $ibs,
        ];
    }

    /**
     * @param  array<string, mixed>  $fiscal
     * @return array{xml: string, v_ipi: string, p_ipi: string}
     */
    private static function blocoIpi(array $fiscal, string $vProd): array
    {
        if (empty($fiscal['incluir_ipi'])) {
            return ['xml' => '', 'v_ipi' => '0.00', 'p_ipi' => '0.00'];
        }

        $ipi = NfeIpiSaida::doFiscal($fiscal, $vProd);
        if ($ipi === null) {
            throw ValidationException::withMessages([
                'ipi' => 'CRT 3 exige CST IPI e código de enquadramento confirmados pelo contador.',
            ]);
        }
        if (($fiscal['ipi_modo'] ?? '') === 'tributado' || bccomp($ipi['v_ipi'], '0', 2) > 0) {
            throw ValidationException::withMessages([
                'ipi' => 'IPI tributado entra no total da NF e nos títulos. A emissão lite permanece com o grupo não tributado até o FAT alinhar.',
            ]);
        }

        return ['xml' => $ipi['xml'], 'v_ipi' => $ipi['v_ipi'], 'p_ipi' => $ipi['p_ipi']];
    }

    /**
     * vUnCom / DANFE — mesma fórmula (total/qtde quando qtde > 0).
     */
    public static function valorUnitario(string|float $qtde, string|float $total, string|float $precoUnitario): string
    {
        $q = (float) $qtde;
        if ($q > 0) {
            return number_format((float) $total / $q, 10, '.', '');
        }

        return number_format((float) $precoUnitario, 10, '.', '');
    }

    /**
     * @param  array{usa_csosn: bool, csosn: ?string, cst_icms: ?string, aliquota_icms: string}  $fiscal
     * @return array{xml: string, v_bc: string, v_icms: string, p: string}
     */
    private static function blocoIcms(array $fiscal, int $origem, string $vProd): array
    {
        if ($fiscal['usa_csosn']) {
            $csosn = $fiscal['csosn'] ?: ProdutoFiscalResolver::CSOSN_DEFAULT;

            return [
                'xml' => '<ICMS><ICMSSN102><orig>'.$origem.'</orig><CSOSN>'.$csosn.'</CSOSN></ICMSSN102></ICMS>',
                'v_bc' => '0.00',
                'v_icms' => '0.00',
                'p' => '0.0000',
            ];
        }

        $cst = $fiscal['cst_icms'] ?: ProdutoFiscalResolver::CST_ICMS_DEFAULT;
        if (in_array($cst, ['40', '41', '50'], true)) {
            return [
                'xml' => '<ICMS><ICMS40><orig>'.$origem.'</orig><CST>'.$cst.'</CST></ICMS40></ICMS>',
                'v_bc' => '0.00',
                'v_icms' => '0.00',
                'p' => '0.0000',
            ];
        }

        $p = self::pct4($fiscal['aliquota_icms']);
        $vBc = self::money2($vProd);
        $vIcms = self::parcela($vBc, $p);

        return [
            'xml' => '<ICMS><ICMS00><orig>'.$origem.'</orig><CST>'.$cst.'</CST>'
                .'<modBC>3</modBC><vBC>'.$vBc.'</vBC><pICMS>'.$p.'</pICMS><vICMS>'.$vIcms.'</vICMS></ICMS00></ICMS>',
            'v_bc' => $vBc,
            'v_icms' => $vIcms,
            'p' => $p,
        ];
    }

    /**
     * @return array{xml: string, v: string}
     */
    private static function blocoPisCofins(string $tag, string $cst, string $vProd, string $aliquota): array
    {
        if (ProdutoFiscalResolver::pisCofinsUsaNt($cst)) {
            return [
                'xml' => '<'.$tag.'><'.$tag.'NT><CST>'.$cst.'</CST></'.$tag.'NT></'.$tag.'>',
                'v' => '0.00',
            ];
        }

        $pTag = $tag === 'PIS' ? 'pPIS' : 'pCOFINS';
        $vTag = $tag === 'PIS' ? 'vPIS' : 'vCOFINS';
        $grupo = in_array($cst, ['01', '02'], true) ? $tag.'Aliq' : $tag.'Outr';
        $p = self::pct4($aliquota);
        $vBc = self::money2($vProd);
        $v = self::parcela($vBc, $p);

        return [
            'xml' => '<'.$tag.'><'.$grupo.'><CST>'.$cst.'</CST><vBC>'.$vBc.'</vBC>'
                .'<'.$pTag.'>'.$p.'</'.$pTag.'><'.$vTag.'>'.$v.'</'.$vTag.'></'.$grupo.'></'.$tag.'>',
            'v' => $v,
        ];
    }

    /**
     * @param  array<string, mixed>  $fiscal
     * @return array{xml: string, vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string}
     */
    private static function ibsCbsItem(Produto $produto, string $vProd, array $fiscal = [], ?Carbon $quando = null): array
    {
        $cstRaw = $produto->cst_cbs ?: ($fiscal['cst_cbs'] ?? null);
        $classeRaw = $produto->cclass_trib ?: ($fiscal['cclass_trib'] ?? null);
        $aliqCbs = $produto->aliquota_cbs;
        if ($aliqCbs === null || $aliqCbs === '') {
            $aliqCbs = $fiscal['aliquota_cbs'] ?? null;
        }
        $calc = NfeIbsCbs::calcular($vProd, $aliqCbs, is_string($cstRaw) ? $cstRaw : (string) ($cstRaw ?? ''), is_string($classeRaw) ? $classeRaw : (string) ($classeRaw ?? ''), $quando);

        return [
            'xml' => NfeIbsCbs::xmlItem($calc),
            'vbc' => $calc['vbc'],
            'vuf' => $calc['vuf'],
            'vmun' => $calc['vmun'],
            'vibs' => $calc['vibs'],
            'vcbs' => $calc['vcbs'],
        ];
    }

    /**
     * @param  array<string, mixed>  $fiscal
     * @return array{xml: string, vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string, c_ativ_sn: string}
     */
    private static function ibsCbsSimplesItem(Produto $produto, string $vProd, array $fiscal = [], ?Carbon $quando = null): array
    {
        $cstRaw = $produto->cst_cbs ?: ($fiscal['cst_cbs'] ?? null);
        $classeRaw = $produto->cclass_trib ?: ($fiscal['cclass_trib'] ?? null);
        $calc = NfeSimplesIbsCbs::calcular(
            $vProd,
            $fiscal['aliquota_ibs_sn'] ?? null,
            $fiscal['aliquota_cbs_sn'] ?? null,
            is_string($cstRaw) ? $cstRaw : (string) ($cstRaw ?? ''),
            is_string($classeRaw) ? $classeRaw : (string) ($classeRaw ?? ''),
            isset($fiscal['c_ativ_sn']) ? (string) $fiscal['c_ativ_sn'] : null,
            $quando,
        );

        return [
            'xml' => NfeSimplesIbsCbs::xmlItem($calc),
            'vbc' => $calc['vbc'],
            'vuf' => '0.00',
            'vmun' => '0.00',
            'vibs' => $calc['v_ibs_sn'],
            'vcbs' => $calc['v_cbs_sn'],
            'c_ativ_sn' => $calc['c_ativ_sn'],
        ];
    }

    private static function parcela(string $base, string $percentual): string
    {
        return self::money2(bcdiv(bcmul($base, $percentual, 8), '100', 8));
    }

    private static function money2(string $n): string
    {
        return number_format((float) $n, 2, '.', '');
    }

    private static function pct4(string $n): string
    {
        return number_format((float) $n, 4, '.', '');
    }
}
