<?php

namespace Tests\Unit;

use App\Services\Fiscal\NfeIbsCbs;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfeIbsCbsTest extends TestCase
{
    public function test_tabela_2027_usa_aliquotas_legais(): void
    {
        $tab = NfeIbsCbs::tabela(Carbon::parse('2027-01-01', 'America/Sao_Paulo'));

        $this->assertSame(2027, $tab['ano']);
        $this->assertSame('0.0500', $tab['p_uf']);
        $this->assertSame('0.0500', $tab['p_mun']);
        $this->assertSame('10.4000', $tab['p_cbs']);
        $this->assertFalse(NfeIbsCbs::ibsCbsEntraNoTotalAPagar(Carbon::parse('2027-01-01')));
    }

    public function test_tabela_2026_permanece_ano_teste(): void
    {
        $tab = NfeIbsCbs::tabela(Carbon::parse('2026-06-01', 'America/Sao_Paulo'));

        $this->assertSame('0.1000', $tab['p_uf']);
        $this->assertSame('0.0000', $tab['p_mun']);
        $this->assertSame('0.9000', $tab['p_cbs']);
    }

    public function test_sem_classificacao_nao_inventa_cst(): void
    {
        $this->expectException(ValidationException::class);
        NfeIbsCbs::calcular('100.00', null, null, null, Carbon::parse('2027-01-01'));
    }

    public function test_tributacao_integral_2027(): void
    {
        $calc = NfeIbsCbs::calcular('100.00', null, '000', '000001', Carbon::parse('2027-01-15'));

        $this->assertSame('0.05', $calc['vuf']);
        $this->assertSame('0.05', $calc['vmun']);
        $this->assertSame('10.40', $calc['vcbs']);
        $this->assertFalse($calc['exige_gred']);
        $xml = NfeIbsCbs::xmlItem($calc);
        $this->assertStringContainsString('<pCBS>10.4000</pCBS>', $xml);
        $this->assertStringNotContainsString('<gRed>', $xml);
    }

    public function test_reducao_emite_gred_e_aliquota_efetiva(): void
    {
        $calc = NfeIbsCbs::calcular('100.00', null, '200', '200002', Carbon::parse('2027-01-15'));

        $this->assertTrue($calc['exige_gred']);
        $this->assertSame('100.0000', $calc['p_red_cbs']);
        $this->assertSame('0.0000', $calc['p_efet_cbs']);
        $this->assertSame('0.00', $calc['vcbs']);
        $xml = NfeIbsCbs::xmlItem($calc);
        $this->assertStringContainsString('<gRed><pRedAliq>100.0000</pRedAliq><pAliqEfet>0.0000</pAliqEfet></gRed>', $xml);
        $this->assertStringContainsString('<pCBS>10.4000</pCBS>', $xml);
    }
}
