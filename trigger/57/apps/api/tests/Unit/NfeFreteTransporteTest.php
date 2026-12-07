<?php

namespace Tests\Unit;

use App\Models\Venda;
use App\Services\Frete\FreteTransportadoras;
use Tests\TestCase;

/**
 * BL-030 — eco frete / transportadora (ADR-017).
 */
class NfeFreteTransporteTest extends TestCase
{
    public function test_cnpj_correios_conhecido(): void
    {
        $this->assertSame('34028316000103', FreteTransportadoras::cnpj('Correios'));
        $this->assertNull(FreteTransportadoras::cnpj('Transportadora XYZ'));
        $this->assertSame(
            'EMPRESA BRASILEIRA DE CORREIOS E TELEGRAFOS',
            FreteTransportadoras::nomeXml('Correios', 'PAC')
        );
    }

    public function test_tem_frete_terceiros(): void
    {
        $v = new Venda([
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'frete_valor' => '10.00',
        ]);
        $this->assertTrue($v->temFreteTerceiros());

        $v2 = new Venda([
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'frete_valor' => '10.00',
        ]);
        $this->assertFalse($v2->temFreteTerceiros());
    }
}
