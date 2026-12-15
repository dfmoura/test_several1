<?php

namespace Tests\Unit;

use App\Services\Fiscal\NfeIpiSaida;
use App\Services\Fiscal\NfePisCofinsSaida;
use PHPUnit\Framework\TestCase;

class NfePisCofinsSaidaTest extends TestCase
{
    public function test_cst01_gera_pisaliq_com_base_e_valor(): void
    {
        $pis = (new NfePisCofinsSaida)->pis('01', '0.65', '2224.67');
        $this->assertSame('01', $pis['cst']);
        $this->assertSame('2224.67', $pis['v_bc']);
        $this->assertSame('14.46', $pis['v_pis']); // 2224.67 * 0.65%
        $this->assertStringContainsString('<PISAliq>', $pis['xml']);
        $this->assertStringContainsString('<vPIS>14.46</vPIS>', $pis['xml']);
    }

    public function test_cst49_sem_aliquota_mantem_base_zero(): void
    {
        $pis = (new NfePisCofinsSaida)->pis('49', '0', '1000.00');
        $this->assertSame('0.00', $pis['v_bc']);
        $this->assertSame('0.00', $pis['v_pis']);
        $this->assertStringContainsString('<PISOutr>', $pis['xml']);
    }

    public function test_ipi_nt_sem_valor(): void
    {
        $ipi = (new NfeIpiSaida)->doPerfil([
            'cst_ipi' => '53',
            'c_enq' => '999',
            'p_ipi' => '0',
        ], '1000.00');
        $this->assertNotNull($ipi);
        $this->assertSame('0.00', $ipi['v_ipi']);
        $this->assertStringContainsString('<IPINT>', $ipi['xml']);
    }

    public function test_ipi_ausente_sem_perfil(): void
    {
        $this->assertNull((new NfeIpiSaida)->doPerfil([], '1000.00'));
    }
}
