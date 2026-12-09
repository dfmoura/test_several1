<?php

namespace Tests\Unit;

use App\Support\DescontoDocumento;
use PHPUnit\Framework\TestCase;

class DescontoDocumentoTest extends TestCase
{
    public function test_aplica_e_limita_ao_bruto(): void
    {
        $ok = DescontoDocumento::aplicarNoBruto('1000.00', '150.00');
        $this->assertSame('150.00', $ok['desconto']);
        $this->assertSame('850.00', $ok['liquido']);

        $cap = DescontoDocumento::aplicarNoBruto('100.00', '250.00');
        $this->assertSame('100.00', $cap['desconto']);
        $this->assertSame('0.00', $cap['liquido']);
    }

    public function test_parcela_sobre_base_de_comissao(): void
    {
        $share = DescontoDocumento::parcelaSobreBase('100.00', '800.00', '1000.00');
        $this->assertSame('80.00', $share);
    }
}
