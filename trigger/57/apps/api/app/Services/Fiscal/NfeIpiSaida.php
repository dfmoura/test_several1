<?php

namespace App\Services\Fiscal;

/**
 * Grupo IPI de saída — só com CST + cEnq confirmados pelo contador.
 * Esta onda emite IPINT (vIPI 0,00). IPITrib fica no motor, sem entrar na NF lite.
 */
final class NfeIpiSaida
{
    /** CST com tributação (IPITrib). */
    public const CST_TRIB = ['00', '49', '50', '99'];

    /** CST de não tributação (IPINT). */
    public const CST_NT = ['01', '02', '03', '04', '05', '51', '52', '53', '54', '55'];

    /**
     * @param  array<string, mixed>  $fiscal
     * @return array{xml: string, v_ipi: string, p_ipi: string, cst: string}|null
     */
    public static function doFiscal(array $fiscal, string $baseItem): ?array
    {
        $cst = preg_replace('/\D/', '', (string) ($fiscal['cst_ipi'] ?? '')) ?: '';
        $cst = strlen($cst) === 2 ? $cst : '';
        $cEnq = preg_replace('/\D/', '', (string) ($fiscal['c_enq'] ?? '')) ?: '';
        $cEnq = strlen($cEnq) === 3 ? $cEnq : '';
        if ($cst === '' || $cEnq === '') {
            return null;
        }

        $modo = (string) ($fiscal['ipi_modo'] ?? 'nao_tributado');
        if ($modo === 'nao_tributado' && ! in_array($cst, self::CST_NT, true)) {
            return null;
        }
        if ($modo === 'tributado' && ! in_array($cst, self::CST_TRIB, true)) {
            return null;
        }

        $base = number_format((float) $baseItem, 2, '.', '');

        if (in_array($cst, self::CST_NT, true)) {
            return [
                'xml' => '<IPI><cEnq>'.$cEnq.'</cEnq><IPINT><CST>'.$cst.'</CST></IPINT></IPI>',
                'v_ipi' => '0.00',
                'p_ipi' => '0.00',
                'cst' => $cst,
            ];
        }

        if (! in_array($cst, self::CST_TRIB, true)) {
            return null;
        }

        $p = number_format((float) ($fiscal['aliquota_ipi'] ?? '0'), 4, '.', '');
        $v = number_format((float) bcdiv(bcmul($base, $p, 8), '100', 8), 2, '.', '');
        $pXml = number_format((float) $p, 2, '.', '');

        return [
            'xml' => '<IPI><cEnq>'.$cEnq.'</cEnq><IPITrib>'
                .'<CST>'.$cst.'</CST>'
                .'<vBC>'.$base.'</vBC>'
                .'<pIPI>'.$pXml.'</pIPI>'
                .'<vIPI>'.$v.'</vIPI>'
                .'</IPITrib></IPI>',
            'v_ipi' => $v,
            'p_ipi' => $pXml,
            'cst' => $cst,
        ];
    }
}
