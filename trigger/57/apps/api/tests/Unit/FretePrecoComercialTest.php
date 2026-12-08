<?php

namespace Tests\Unit;

use App\Services\Frete\FretePrecoComercial;
use Tests\TestCase;

class FretePrecoComercialTest extends TestCase
{
    public function test_desligado_preserva_preco_api(): void
    {
        config(['literp.frete.preco_comercial.ativo' => false]);

        $this->assertSame('18.61', FretePrecoComercial::aplicar(18.61));
        $this->assertSame('22.07', FretePrecoComercial::aplicar('22.07'));
        $this->assertSame('20.00', FretePrecoComercial::aplicar(20));
    }

    public function test_ativo_ceil_mais_acrescimo(): void
    {
        config([
            'literp.frete.preco_comercial.ativo' => true,
            'literp.frete.preco_comercial.acrescimo' => 10,
        ]);

        // 18.61 → ceil 19 + 10 = 29
        $this->assertSame('29.00', FretePrecoComercial::aplicar(18.61));
        // 22.07 → 23 + 10 = 33
        $this->assertSame('33.00', FretePrecoComercial::aplicar(22.07));
        // inteiro exato: 20 → 20 + 10 = 30
        $this->assertSame('30.00', FretePrecoComercial::aplicar(20.00));
    }

    public function test_acrescimo_customizado(): void
    {
        config([
            'literp.frete.preco_comercial.ativo' => true,
            'literp.frete.preco_comercial.acrescimo' => 5,
        ]);

        $this->assertSame('24.00', FretePrecoComercial::aplicar(18.61));
    }
}
