<?php

namespace Tests\Unit;

use App\Services\Fiscal\NfeIbsCbs;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

class NfeIbsCbsTest extends TestCase
{
    public function test_aliquotas_ano_teste_2026(): void
    {
        $calc = NfeIbsCbs::calcular('1000.00');

        $this->assertSame('1000.00', $calc['vbc']);
        $this->assertSame('0.1000', $calc['p_uf']);
        $this->assertSame('0.0000', $calc['p_mun']);
        $this->assertSame('0.9000', $calc['p_cbs']);
        $this->assertSame('1.00', $calc['vuf']);
        $this->assertSame('0.00', $calc['vmun']);
        $this->assertSame('1.00', $calc['vibs']);
        $this->assertSame('9.00', $calc['vcbs']);
    }

    public function test_vitem_em_2026_nao_soma_ibs_cbs(): void
    {
        $vItem = NfeIbsCbs::vItem(
            '2177.55',
            '2.18',
            '19.60',
            new DateTimeImmutable('2026-12-09 15:00:00', new \DateTimeZone('America/Sao_Paulo')),
        );

        $this->assertSame('2177.55', $vItem);
        $this->assertTrue(NfeIbsCbs::anoTransicao(2026));
    }

    public function test_vitem_a_partir_de_2027_soma_ibs_cbs(): void
    {
        $vItem = NfeIbsCbs::vItem(
            '2177.55',
            '2.18',
            '19.60',
            new DateTimeImmutable('2027-01-15 10:00:00', new \DateTimeZone('America/Sao_Paulo')),
        );

        $this->assertSame('2199.33', $vItem);
        $this->assertFalse(NfeIbsCbs::anoTransicao(2027));
    }
}
