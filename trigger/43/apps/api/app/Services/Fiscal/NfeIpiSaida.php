<?php

namespace App\Services\Fiscal;

use App\Support\PadraoDecimal;

/**
 * Grupo IPI de saída — só quando o perfil traz CST + cEnq (sem inventar TIPI).
 */
final class NfeIpiSaida
{
    /** CST com tributação (IPITrib). */
    private const CST_TRIB = ['00', '49', '50', '99'];

    /** CST de não tributação (IPINT). */
    private const CST_NT = ['01', '02', '03', '04', '05', '51', '52', '53', '54', '55'];

    /**
     * @param  array<string, mixed>  $trib  resultado do PerfilFiscalResolver
     * @return array{xml: string, v_ipi: string, p_ipi: string, cst: ?string}|null
     */
    public function doPerfil(array $trib, string $baseItem): ?array
    {
        $cst = preg_replace('/\D/', '', (string) ($trib['cst_ipi'] ?? '')) ?: '';
        $cst = strlen($cst) === 2 ? $cst : '';
        $cEnq = preg_replace('/\D/', '', (string) ($trib['c_enq'] ?? '')) ?: '';
        $cEnq = strlen($cEnq) === 3 ? $cEnq : '';
        if ($cst === '' || $cEnq === '') {
            return null;
        }

        $p = PadraoDecimal::roundHalfUp((string) ($trib['p_ipi'] ?? '0'), PadraoDecimal::SCALE_PERCENT);
        $base = PadraoDecimal::roundHalfUp($baseItem, PadraoDecimal::SCALE_MONEY);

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

        $v = PadraoDecimal::roundHalfUp(
            bcmul($base, bcdiv($p, '100', 8), 8),
            PadraoDecimal::SCALE_MONEY
        );
        $pXml = PadraoDecimal::roundHalfUp($p, PadraoDecimal::SCALE_MONEY);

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
