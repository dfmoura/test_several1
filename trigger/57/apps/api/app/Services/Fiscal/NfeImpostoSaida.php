<?php

namespace App\Services\Fiscal;

use App\Models\Produto;

/**
 * Imposto de item NF-e saída (lite): ICMS + PIS/COFINS + IBS/CBS.
 * Simples/MEI (CSOSN) permanece sem débito ICMS; CRT 2/3 calcula alíquotas.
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
     *   p_icms: string,
     *   ibs: array{vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string}
     * }
     */
    public static function montar(array $fiscal, Produto $produto, string $vProd, bool $incluirIbscbs): array
    {
        $origem = (int) $fiscal['origem'];
        $icms = self::blocoIcms($fiscal, $origem, $vProd);
        $pis = self::blocoPisCofins('PIS', (string) $fiscal['cst_pis'], $vProd, (string) $fiscal['aliquota_pis']);
        $cofins = self::blocoPisCofins('COFINS', (string) $fiscal['cst_cofins'], $vProd, (string) $fiscal['aliquota_cofins']);
        $ibs = $incluirIbscbs
            ? self::ibsCbsItem($produto, $vProd)
            : ['xml' => '', 'vbc' => '0.00', 'vuf' => '0.00', 'vmun' => '0.00', 'vibs' => '0.00', 'vcbs' => '0.00'];

        return [
            'xml' => '<imposto>'.$icms['xml'].$pis['xml'].$cofins['xml'].$ibs['xml'].'</imposto>',
            'v_bc_icms' => $icms['v_bc'],
            'v_icms' => $icms['v_icms'],
            'v_pis' => $pis['v'],
            'v_cofins' => $cofins['v'],
            'p_icms' => $icms['p'],
            'ibs' => $ibs,
        ];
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
     * @return array{xml: string, vbc: string, vuf: string, vmun: string, vibs: string, vcbs: string}
     */
    private static function ibsCbsItem(Produto $produto, string $vProd): array
    {
        $cst = preg_replace('/\D/', '', (string) ($produto->cst_cbs ?? '')) ?: '000';
        $cst = str_pad(substr($cst, 0, 3), 3, '0', STR_PAD_LEFT);
        $classe = preg_replace('/\D/', '', (string) ($produto->cclass_trib ?? '')) ?: '';
        if (strlen($classe) !== 6 || ! str_starts_with($classe, $cst)) {
            $classe = $cst.'001';
        }

        $calc = NfeIbsCbs::calcular($vProd, $produto->aliquota_cbs);
        $xml = '<IBSCBS>'
            .'<CST>'.$cst.'</CST>'
            .'<cClassTrib>'.$classe.'</cClassTrib>'
            .'<gIBSCBS>'
            .'<vBC>'.$calc['vbc'].'</vBC>'
            .'<gIBSUF><pIBSUF>'.$calc['p_uf'].'</pIBSUF><vIBSUF>'.$calc['vuf'].'</vIBSUF></gIBSUF>'
            .'<gIBSMun><pIBSMun>'.$calc['p_mun'].'</pIBSMun><vIBSMun>'.$calc['vmun'].'</vIBSMun></gIBSMun>'
            .'<vIBS>'.$calc['vibs'].'</vIBS>'
            .'<gCBS><pCBS>'.$calc['p_cbs'].'</pCBS><vCBS>'.$calc['vcbs'].'</vCBS></gCBS>'
            .'</gIBSCBS>'
            .'</IBSCBS>';

        return [
            'xml' => $xml,
            'vbc' => $calc['vbc'],
            'vuf' => $calc['vuf'],
            'vmun' => $calc['vmun'],
            'vibs' => $calc['vibs'],
            'vcbs' => $calc['vcbs'],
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
