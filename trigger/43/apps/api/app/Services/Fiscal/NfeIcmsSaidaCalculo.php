<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Services\Cadastros\EmpresaFiscalRules;
use App\Support\PadraoDecimal;

/**
 * Valores de ICMS do item de saída — mesma álgebra do XML (ADR_PERFIL_FISCAL_OPERACAO).
 * Prévia DANFE e NfeXmlBuilder consomem daqui; sem segundo motor.
 */
final class NfeIcmsSaidaCalculo
{
    /**
     * @param  array<string, mixed>  $trib  resultado de PerfilFiscalResolver::paraItem
     * @return array{
     *   v_bc: string,
     *   v_icms: string,
     *   p_icms: string,
     *   cst_ou_csosn: string,
     *   grupo: 'ICMSSN102'|'ICMS40'|'ICMS00'|'ICMS90'|'incompleto',
     *   mod_bc: int,
     * }
     */
    public function valores(Empresa $empresa, array $trib, string $baseItem, ?string $csosnFallback = null): array
    {
        $crt = (int) ($empresa->crt ?? 1);
        $cst = preg_replace('/\D/', '', (string) ($trib['cst_icms'] ?? '')) ?: '';
        $pIcms = PadraoDecimal::roundHalfUp((string) ($trib['p_icms'] ?? '0'), PadraoDecimal::SCALE_PERCENT);
        $modBc = (int) ($trib['mod_bc'] ?? 3);
        $csosn = preg_replace('/\D/', '', (string) ($csosnFallback ?: ($trib['csosn'] ?? ''))) ?: '';

        if (EmpresaFiscalRules::isCrtSimples($crt)) {
            $cod = $csosn !== '' ? $csosn : FiscalSaidaDefaults::CSOSN_SIMPLES;
            if (! in_array($cod, ['102', '103', '300', '400'], true)) {
                $cod = FiscalSaidaDefaults::CSOSN_SIMPLES;
            }

            return [
                'v_bc' => '0.00',
                'v_icms' => '0.00',
                'p_icms' => '0.00',
                'cst_ou_csosn' => $cod,
                'grupo' => 'ICMSSN102',
                'mod_bc' => $modBc,
            ];
        }

        if ($cst === '') {
            return [
                'v_bc' => '0.00',
                'v_icms' => '0.00',
                'p_icms' => '0.00',
                'cst_ou_csosn' => $csosn !== '' ? $csosn : '—',
                'grupo' => 'incompleto',
                'mod_bc' => $modBc,
            ];
        }

        $cst = str_pad(substr($cst, -2), 2, '0', STR_PAD_LEFT);

        if (in_array($cst, ['40', '41', '50'], true)) {
            return [
                'v_bc' => '0.00',
                'v_icms' => '0.00',
                'p_icms' => '0.00',
                'cst_ou_csosn' => $cst,
                'grupo' => 'ICMS40',
                'mod_bc' => $modBc,
            ];
        }

        $vBc = PadraoDecimal::roundHalfUp($baseItem, PadraoDecimal::SCALE_MONEY);
        $vIcms = PadraoDecimal::roundHalfUp(
            bcmul($vBc, bcdiv($pIcms, '100', 8), 8),
            PadraoDecimal::SCALE_MONEY
        );
        $pExibir = PadraoDecimal::roundHalfUp($pIcms, PadraoDecimal::SCALE_MONEY);

        return [
            'v_bc' => $vBc,
            'v_icms' => $vIcms,
            'p_icms' => $pExibir,
            'cst_ou_csosn' => $cst,
            'grupo' => $cst === '00' ? 'ICMS00' : 'ICMS90',
            'mod_bc' => $modBc,
        ];
    }
}
