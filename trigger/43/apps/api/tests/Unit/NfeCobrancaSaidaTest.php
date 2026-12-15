<?php

namespace Tests\Unit;

use App\Models\Faturamento;
use App\Models\Titulo;
use App\Services\Financeiro\FaturamentoService;
use App\Services\Fiscal\NfeCobrancaSaida;
use Carbon\Carbon;
use Illuminate\Support\Collection;
use Tests\TestCase;

class NfeCobrancaSaidaTest extends TestCase
{
    public function test_parecer_sinal_mais_28_ddl_soma_vnf_e_ind_pag_prazo(): void
    {
        $emissao = Carbon::parse('2026-12-04');
        $fat = new Faturamento([
            'codigo' => 'FAT-2026-00005',
            'forma_pagamento' => 'BOLETO',
            'valor_adiantamento' => '1006.00',
            'valor_a_cobrar' => '1218.67',
        ]);
        $saldo = new Titulo([
            'origem' => FaturamentoService::ORIGEM_FATURA,
            'parcela' => 1,
            'valor' => '1218.67',
            'vencimento' => '2027-01-01',
            'status' => Titulo::STATUS_ABERTO,
        ]);
        $fat->setRelation('titulos', new Collection([$saldo]));
        $fat->setRelation('adiantamentoTitulo', null);

        $cobr = (new NfeCobrancaSaida)->montar($fat, '2224.67', $emissao);

        $this->assertSame(1, $cobr['ind_pag']);
        $this->assertCount(2, $cobr['duplicatas']);
        $this->assertSame('1006.00', $cobr['duplicatas'][0]['valor']);
        $this->assertSame('1218.67', $cobr['duplicatas'][1]['valor']);
        $this->assertSame('2027-01-01', $cobr['duplicatas'][1]['vencimento']);
        $this->assertSame('2224.67', $cobr['fatura']['v_liq']);

        $somaDup = '0.00';
        foreach ($cobr['duplicatas'] as $d) {
            $somaDup = bcadd($somaDup, $d['valor'], 2);
        }
        $this->assertSame('2224.67', $somaDup);

        $this->assertCount(2, $cobr['pagamentos']);
        $this->assertSame(0, $cobr['pagamentos'][0]['ind_pag']);
        $this->assertSame('17', $cobr['pagamentos'][0]['t_pag']); // PIX do sinal
        $this->assertSame('1006.00', $cobr['pagamentos'][0]['v_pag']);
        $this->assertSame(1, $cobr['pagamentos'][1]['ind_pag']);
        $this->assertSame('15', $cobr['pagamentos'][1]['t_pag']); // boleto
        $this->assertSame('1218.67', $cobr['pagamentos'][1]['v_pag']);

        $xmlCobr = (new NfeCobrancaSaida)->cobrXml($cobr);
        $this->assertStringContainsString('<cobr>', $xmlCobr);
        $this->assertStringContainsString('<vDup>1006.00</vDup>', $xmlCobr);
        $this->assertStringContainsString('<vDup>1218.67</vDup>', $xmlCobr);
        $this->assertStringContainsString('<dVenc>2027-01-01</dVenc>', $xmlCobr);

        $xmlPag = (new NfeCobrancaSaida)->pagXml($cobr);
        $this->assertStringContainsString('<indPag>0</indPag>', $xmlPag);
        $this->assertStringContainsString('<indPag>1</indPag>', $xmlPag);
        $this->assertStringContainsString('<tPag>15</tPag>', $xmlPag);
        $this->assertStringContainsString('<vPag>1218.67</vPag>', $xmlPag);
    }

    public function test_uma_parcela_28_ddl_sem_sinal_e_ind_pag_1(): void
    {
        $emissao = Carbon::parse('2026-12-04');
        $fat = new Faturamento([
            'codigo' => 'FAT-2026-00099',
            'forma_pagamento' => 'BOLETO',
            'valor_adiantamento' => '0.00',
            'valor_a_cobrar' => '500.00',
        ]);
        $tit = new Titulo([
            'origem' => FaturamentoService::ORIGEM_FATURA,
            'valor' => '500.00',
            'vencimento' => '2027-01-01',
            'status' => Titulo::STATUS_ABERTO,
        ]);
        $fat->setRelation('titulos', new Collection([$tit]));
        $fat->setRelation('adiantamentoTitulo', null);

        $cobr = (new NfeCobrancaSaida)->montar($fat, '500.00', $emissao);

        $this->assertSame(1, $cobr['ind_pag']);
        $this->assertCount(1, $cobr['pagamentos']);
        $this->assertSame(1, $cobr['pagamentos'][0]['ind_pag']);
        $this->assertSame('500.00', $cobr['duplicatas'][0]['valor']);
    }

    public function test_a_vista_sem_titulo_usa_emissao_e_ind_pag_0(): void
    {
        $emissao = Carbon::parse('2026-12-04');
        $fat = new Faturamento([
            'codigo' => 'FAT-AVISTA',
            'forma_pagamento' => 'PIX',
            'valor_adiantamento' => '0.00',
            'valor_a_cobrar' => '100.00',
        ]);
        $fat->setRelation('titulos', new Collection);
        $fat->setRelation('adiantamentoTitulo', null);

        $cobr = (new NfeCobrancaSaida)->montar($fat, '100.00', $emissao);

        $this->assertSame(0, $cobr['ind_pag']);
        $this->assertSame('2026-12-04', $cobr['duplicatas'][0]['vencimento']);
        $this->assertSame('17', $cobr['pagamentos'][0]['t_pag']);
    }
}
