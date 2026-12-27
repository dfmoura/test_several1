<?php

namespace Tests\Unit;

use App\Support\UnidadesMedida;
use PHPUnit\Framework\TestCase;

class UnidadesMedidaTest extends TestCase
{
    public function test_catalog_matches_estudo_32_official_set(): void
    {
        $codes = UnidadesMedida::codes();

        $this->assertSame(
            ['RL', 'M', 'M2', 'KG', 'G', 'UN', 'MIL', 'L', 'CX', 'PCT'],
            $codes
        );
        $this->assertCount(count($codes), UnidadesMedida::catalog());
        $this->assertSame('in:RL,M,M2,KG,G,UN,MIL,L,CX,PCT', UnidadesMedida::validationRule());
    }

    public function test_inteira_no_packing_inclui_rolo_e_unidade(): void
    {
        $this->assertTrue(UnidadesMedida::inteiraNoPacking('RL'));
        $this->assertTrue(UnidadesMedida::inteiraNoPacking('un'));
        $this->assertTrue(UnidadesMedida::inteiraNoPacking('CX'));
        $this->assertTrue(UnidadesMedida::inteiraNoPacking('PCT'));
        $this->assertFalse(UnidadesMedida::inteiraNoPacking('KG'));
        $this->assertFalse(UnidadesMedida::inteiraNoPacking('M'));
        $this->assertFalse(UnidadesMedida::contada('RL'));
    }

    public function test_is_official_is_case_insensitive(): void
    {
        $this->assertTrue(UnidadesMedida::isOfficial('mil'));
        $this->assertTrue(UnidadesMedida::isOfficial('KG'));
        $this->assertTrue(UnidadesMedida::isOfficial('pct'));
        $this->assertFalse(UnidadesMedida::isOfficial('PC'));
        $this->assertFalse(UnidadesMedida::isOfficial(null));
        $this->assertFalse(UnidadesMedida::isOfficial(''));
    }
}
