<?php

namespace Tests\Unit;

use App\Services\Fiscal\NfeSimplesIbsCbs;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfeSimplesIbsCbsTest extends TestCase
{
    public function test_janeiro_crt1_ainda_nao_obriga(): void
    {
        $quando = Carbon::parse('2027-01-15 10:00:00', 'America/Sao_Paulo');

        $this->assertFalse(NfeSimplesIbsCbs::obrigatorio($quando));
        $this->assertSame('nenhum', NfeSimplesIbsCbs::modoSaida(1, $quando));
        $this->assertSame('nenhum', NfeSimplesIbsCbs::modoSaida(4, $quando));
        $this->assertSame('regular', NfeSimplesIbsCbs::modoSaida(3, $quando));
    }

    public function test_marco_crt1_usa_grupo_simples_e_mei_continua_fora(): void
    {
        $quando = Carbon::parse('2027-03-01 00:00:00', 'America/Sao_Paulo');

        $this->assertTrue(NfeSimplesIbsCbs::obrigatorio($quando));
        $this->assertSame('simples_sn', NfeSimplesIbsCbs::modoSaida(1, $quando));
        $this->assertSame('nenhum', NfeSimplesIbsCbs::modoSaida(4, $quando));
        $this->assertSame('regular', NfeSimplesIbsCbs::modoSaida(3, $quando));
    }

    public function test_sem_aliquota_nao_inventa_percentual(): void
    {
        $this->expectException(ValidationException::class);
        NfeSimplesIbsCbs::calcular('100.00', null, '0.6132', '000', '000001', '01');
    }

    public function test_calcula_com_aliquota_do_contador(): void
    {
        $calc = NfeSimplesIbsCbs::calcular(
            '100.00',
            '0.0068',
            '0.6132',
            '000',
            '000001',
            '01',
            Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'),
        );

        $this->assertSame('01', $calc['c_ativ_sn']);
        $this->assertSame('0.0068', $calc['p_ibs_sn']);
        $this->assertSame('0.6132', $calc['p_cbs_sn']);
        $this->assertSame('0.01', $calc['v_ibs_sn']);
        $this->assertSame('0.61', $calc['v_cbs_sn']);
        $xml = NfeSimplesIbsCbs::xmlItem($calc);
        $this->assertStringContainsString('<gTribSN>', $xml);
        $this->assertStringNotContainsString('<gIBSCBS>', $xml);
        $this->assertStringContainsString('<pIBSSN>0.0068</pIBSSN>', $xml);
    }
}
