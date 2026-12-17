<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Services\Fiscal\FiscalSaidaDefaults;
use App\Services\Fiscal\NfeIcmsSaidaCalculo;
use Tests\TestCase;

class NfeIcmsSaidaCalculoTest extends TestCase
{
    public function test_simples_sem_bc_nem_aliquota(): void
    {
        $empresa = new Empresa(['crt' => 1]);
        $calc = (new NfeIcmsSaidaCalculo)->valores(
            $empresa,
            [
                'cst_icms' => null,
                'csosn' => FiscalSaidaDefaults::CSOSN_SIMPLES,
                'p_icms' => '0.0000',
                'mod_bc' => 3,
            ],
            '1000.00',
        );

        $this->assertSame('ICMSSN102', $calc['grupo']);
        $this->assertSame('0.00', $calc['v_bc']);
        $this->assertSame('0.00', $calc['v_icms']);
        $this->assertSame('0.00', $calc['p_icms']);
        $this->assertSame(FiscalSaidaDefaults::CSOSN_SIMPLES, $calc['cst_ou_csosn']);
    }

    public function test_crt2_sublimite_usa_csosn_como_simples(): void
    {
        $empresa = new Empresa(['crt' => 2]);
        $calc = (new NfeIcmsSaidaCalculo)->valores(
            $empresa,
            [
                'cst_icms' => '00',
                'csosn' => FiscalSaidaDefaults::CSOSN_SIMPLES,
                'p_icms' => '18.0000',
                'mod_bc' => 3,
            ],
            '1000.00',
        );

        $this->assertSame('ICMSSN102', $calc['grupo']);
        $this->assertSame('0.00', $calc['v_bc']);
        $this->assertSame(FiscalSaidaDefaults::CSOSN_SIMPLES, $calc['cst_ou_csosn']);
    }

    public function test_cst00_aplica_bc_e_aliquota_do_perfil(): void
    {
        $empresa = new Empresa(['crt' => 3]);
        $calc = (new NfeIcmsSaidaCalculo)->valores(
            $empresa,
            [
                'cst_icms' => '00',
                'csosn' => null,
                'p_icms' => '18.0000',
                'mod_bc' => 3,
            ],
            '1000.00',
        );

        $this->assertSame('ICMS00', $calc['grupo']);
        $this->assertSame('1000.00', $calc['v_bc']);
        $this->assertSame('180.00', $calc['v_icms']);
        $this->assertSame('18.00', $calc['p_icms']);
        $this->assertSame('00', $calc['cst_ou_csosn']);
    }

    public function test_cst40_isento_sem_bc(): void
    {
        $empresa = new Empresa(['crt' => 3]);
        $calc = (new NfeIcmsSaidaCalculo)->valores(
            $empresa,
            [
                'cst_icms' => '40',
                'csosn' => null,
                'p_icms' => '18.0000',
                'mod_bc' => 3,
            ],
            '1000.00',
        );

        $this->assertSame('ICMS40', $calc['grupo']);
        $this->assertSame('0.00', $calc['v_bc']);
        $this->assertSame('0.00', $calc['v_icms']);
        $this->assertSame('0.00', $calc['p_icms']);
        $this->assertSame('40', $calc['cst_ou_csosn']);
    }

    public function test_regime_normal_sem_cst_incompleto(): void
    {
        $empresa = new Empresa(['crt' => 3]);
        $calc = (new NfeIcmsSaidaCalculo)->valores(
            $empresa,
            [
                'cst_icms' => null,
                'csosn' => null,
                'p_icms' => '0.0000',
                'mod_bc' => 3,
            ],
            '1000.00',
        );

        $this->assertSame('incompleto', $calc['grupo']);
        $this->assertSame('0.00', $calc['v_bc']);
        $this->assertSame('0.00', $calc['v_icms']);
    }
}
