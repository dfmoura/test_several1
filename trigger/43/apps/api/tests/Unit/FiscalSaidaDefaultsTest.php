<?php

namespace Tests\Unit;

use App\Services\Fiscal\FiscalSaidaDefaults;
use PHPUnit\Framework\TestCase;

class FiscalSaidaDefaultsTest extends TestCase
{
    public function test_natureza_mista_quando_pa_e_revenda(): void
    {
        $this->assertSame(
            FiscalSaidaDefaults::NATUREZA_MISTA,
            FiscalSaidaDefaults::naturezaDoConjunto(['REV', 'PA-ETQ'], FiscalSaidaDefaults::NATUREZA_REV),
        );
        $this->assertSame(
            FiscalSaidaDefaults::NATUREZA_PA,
            FiscalSaidaDefaults::naturezaDoConjunto(['PA-ETQ'], FiscalSaidaDefaults::NATUREZA_PA),
        );
        $this->assertSame(
            FiscalSaidaDefaults::NATUREZA_REV,
            FiscalSaidaDefaults::naturezaDoConjunto(['REV'], FiscalSaidaDefaults::NATUREZA_REV),
        );
        $this->assertLessThanOrEqual(60, mb_strlen(FiscalSaidaDefaults::NATUREZA_MISTA));
    }

    public function test_mei_cfop_venda_5102_mesmo_producao(): void
    {
        $this->assertSame('5102', FiscalSaidaDefaults::cfopSaida('PA-ETQ', 'MG', 'MG', '5101', 4));
        $this->assertSame('6102', FiscalSaidaDefaults::cfopSaida('PA-ETQ', 'MG', 'SP', null, 4));
        $this->assertSame('5101', FiscalSaidaDefaults::cfopSaida('PA-ETQ', 'MG', 'MG', null, 1));
        $this->assertSame('5102', FiscalSaidaDefaults::cfopSaida('REV', 'MG', 'MG', null, 1));
    }
}
