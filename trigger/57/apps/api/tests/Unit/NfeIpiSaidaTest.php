<?php

namespace Tests\Unit;

use App\Services\Fiscal\NfeIpiSaida;
use PHPUnit\Framework\TestCase;

class NfeIpiSaidaTest extends TestCase
{
    public function test_nt_com_cst_e_cenq_gera_ipint_sem_valor(): void
    {
        $ipi = NfeIpiSaida::doFiscal([
            'ipi_modo' => 'nao_tributado',
            'cst_ipi' => '53',
            'c_enq' => '999',
        ], '1000.00');

        $this->assertNotNull($ipi);
        $this->assertSame('0.00', $ipi['v_ipi']);
        $this->assertStringContainsString('<IPINT><CST>53</CST></IPINT>', $ipi['xml']);
        $this->assertStringContainsString('<cEnq>999</cEnq>', $ipi['xml']);
    }

    public function test_sem_cst_ou_cenq_nao_inventa_grupo(): void
    {
        $this->assertNull(NfeIpiSaida::doFiscal([], '100.00'));
        $this->assertNull(NfeIpiSaida::doFiscal(['cst_ipi' => '53'], '100.00'));
    }

    public function test_modo_nt_recusa_cst_tributado(): void
    {
        $this->assertNull(NfeIpiSaida::doFiscal([
            'ipi_modo' => 'nao_tributado',
            'cst_ipi' => '50',
            'c_enq' => '999',
            'aliquota_ipi' => '5.0000',
        ], '100.00'));
    }
}
