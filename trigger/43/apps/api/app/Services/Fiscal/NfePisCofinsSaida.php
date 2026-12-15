<?php

namespace App\Services\Fiscal;

use App\Support\PadraoDecimal;

/**
 * PIS/COFINS do item de saída a partir do perfil — sem inventar CST 01 com base zero.
 */
final class NfePisCofinsSaida
{
    /** CST com alíquota ad valorem (grupo *Aliq). */
    private const CST_ALIQ = ['01', '02'];

    /** CST de não tributação (grupo *NT). */
    private const CST_NT = ['04', '05', '06', '07', '08', '09'];

    /**
     * @return array{xml: string, v_bc: string, v_pis: string, cst: string, p_pis: string}
     */
    public function pis(string $cst, string $pAliq, string $baseItem): array
    {
        return $this->montar('PIS', $cst, $pAliq, $baseItem);
    }

    /**
     * @return array{xml: string, v_bc: string, v_cofins: string, cst: string, p_cofins: string}
     */
    public function cofins(string $cst, string $pAliq, string $baseItem): array
    {
        $r = $this->montar('COFINS', $cst, $pAliq, $baseItem);

        return [
            'xml' => $r['xml'],
            'v_bc' => $r['v_bc'],
            'v_cofins' => $r['v_pis'],
            'cst' => $r['cst'],
            'p_cofins' => $r['p_pis'],
        ];
    }

    /**
     * @return array{xml: string, v_bc: string, v_pis: string, cst: string, p_pis: string}
     */
    private function montar(string $tag, string $cst, string $pAliq, string $baseItem): array
    {
        $cst = str_pad(substr(preg_replace('/\D/', '', $cst) ?: '49', -2), 2, '0', STR_PAD_LEFT);
        $p = PadraoDecimal::roundHalfUp($pAliq, PadraoDecimal::SCALE_PERCENT);
        $base = PadraoDecimal::roundHalfUp($baseItem, PadraoDecimal::SCALE_MONEY);

        if (in_array($cst, self::CST_ALIQ, true)) {
            $v = PadraoDecimal::roundHalfUp(
                bcmul($base, bcdiv($p, '100', 8), 8),
                PadraoDecimal::SCALE_MONEY
            );
            $pXml = PadraoDecimal::roundHalfUp($p, PadraoDecimal::SCALE_MONEY);
            $inner = $tag.'Aliq';

            return [
                'xml' => '<'.$tag.'><'.$inner.'>'
                    .'<CST>'.$cst.'</CST>'
                    .'<vBC>'.$base.'</vBC>'
                    .'<p'.$tag.'>'.$pXml.'</p'.$tag.'>'
                    .'<v'.$tag.'>'.$v.'</v'.$tag.'>'
                    .'</'.$inner.'></'.$tag.'>',
                'v_bc' => $base,
                'v_pis' => $v,
                'cst' => $cst,
                'p_pis' => $pXml,
            ];
        }

        if (in_array($cst, self::CST_NT, true)) {
            $inner = $tag.'NT';

            return [
                'xml' => '<'.$tag.'><'.$inner.'><CST>'.$cst.'</CST></'.$inner.'></'.$tag.'>',
                'v_bc' => '0.00',
                'v_pis' => '0.00',
                'cst' => $cst,
                'p_pis' => '0.00',
            ];
        }

        $inner = $tag.'Outr';
        $v = '0.00';
        $bc = '0.00';
        $pXml = '0.00';
        if (bccomp($p, '0', PadraoDecimal::SCALE_PERCENT) > 0) {
            $bc = $base;
            $v = PadraoDecimal::roundHalfUp(
                bcmul($base, bcdiv($p, '100', 8), 8),
                PadraoDecimal::SCALE_MONEY
            );
            $pXml = PadraoDecimal::roundHalfUp($p, PadraoDecimal::SCALE_MONEY);
        }

        return [
            'xml' => '<'.$tag.'><'.$inner.'>'
                .'<CST>'.$cst.'</CST>'
                .'<vBC>'.$bc.'</vBC>'
                .'<p'.$tag.'>'.$pXml.'</p'.$tag.'>'
                .'<v'.$tag.'>'.$v.'</v'.$tag.'>'
                .'</'.$inner.'></'.$tag.'>',
            'v_bc' => $bc,
            'v_pis' => $v,
            'cst' => $cst,
            'p_pis' => $pXml,
        ];
    }
}
