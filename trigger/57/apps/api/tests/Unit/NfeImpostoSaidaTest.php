<?php

namespace Tests\Unit;

use App\Models\Produto;
use App\Services\Fiscal\NfeImpostoSaida;
use App\Services\Fiscal\ProdutoFiscalResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NfeImpostoSaidaTest extends TestCase
{
    use RefreshDatabase;

    public function test_valor_unitario_usa_total_sobre_qtde(): void
    {
        $this->assertSame(
            '92.3362264151',
            NfeImpostoSaida::valorUnitario('53', '4893.82', '90')
        );
    }

    public function test_simples_csosn_sem_debito_icms_pis_nt(): void
    {
        $produto = $this->produto(['csosn' => '102']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 1, 'MG', 'MG');
        $out = NfeImpostoSaida::montar($fiscal, $produto, '100.00', false);

        $this->assertTrue($fiscal['usa_csosn']);
        $this->assertSame('07', $fiscal['cst_pis']);
        $this->assertSame('0.00', $out['v_icms']);
        $this->assertSame('0.00', $out['v_pis']);
        $this->assertStringContainsString('ICMSSN102', $out['xml']);
        $this->assertStringContainsString('PISNT', $out['xml']);
    }

    public function test_crt3_calcula_icms_pis_cofins_como_nf_6881(): void
    {
        $produto = $this->produto([
            'ncm' => '39191090',
            'cst_icms' => '00',
        ]);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 3, 'MG', 'MG');
        $out = NfeImpostoSaida::montar($fiscal, $produto, '4893.82', true);

        $this->assertFalse($fiscal['usa_csosn']);
        $this->assertSame('01', $fiscal['cst_pis']);
        $this->assertSame('01', $fiscal['cst_cofins']);
        $this->assertSame('12.0000', $fiscal['aliquota_icms']);
        $this->assertSame('4893.82', $out['v_bc_icms']);
        $this->assertSame('587.26', $out['v_icms']);
        $this->assertSame('80.75', $out['v_pis']);
        $this->assertSame('374.38', $out['v_cofins']);
        $this->assertStringContainsString('ICMS00', $out['xml']);
        $this->assertStringContainsString('PISAliq', $out['xml']);
        $this->assertStringContainsString('IBSCBS', $out['xml']);
    }

    public function test_crt3_cst_40_sem_icms(): void
    {
        $produto = $this->produto(['cst_icms' => '40']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 3, 'MG', 'SP');
        $out = NfeImpostoSaida::montar($fiscal, $produto, '200.00', false);

        $this->assertSame('0.00', $out['v_icms']);
        $this->assertStringContainsString('ICMS40', $out['xml']);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function produto(array $extra = []): Produto
    {
        return Produto::query()->create(array_merge([
            'codigo' => 'PRD-FISCAL-'.uniqid(),
            'descricao' => 'Produto fiscal teste',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ], $extra));
    }
}
