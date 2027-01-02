<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Produto;
use App\Models\SetupFiscal;
use App\Services\Fiscal\NfeImpostoSaida;
use App\Services\Fiscal\ProdutoFiscalResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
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
        $this->assertStringNotContainsString('<IPI>', $out['xml']);
        $this->assertSame('0.00', $out['v_ipi']);
    }

    public function test_crt3_calcula_icms_pis_cofins_como_nf_6881(): void
    {
        $this->setupCrt3IpiNt();
        $produto = $this->produto([
            'ncm' => '39191090',
            'cst_icms' => '00',
            'aliquota_icms' => '12.0000',
            'aliquota_pis' => '1.6500',
            'aliquota_cofins' => '7.6500',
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
        $this->assertStringContainsString('<IPINT><CST>53</CST></IPINT>', $out['xml']);
        $this->assertStringContainsString('PISAliq', $out['xml']);
        $this->assertStringContainsString('IBSCBS', $out['xml']);
        $this->assertStringContainsString('<CST>000</CST>', $out['xml']);
        $this->assertStringContainsString('<cClassTrib>000001</cClassTrib>', $out['xml']);
        $this->assertStringContainsString('<pIBSUF>0.0500</pIBSUF>', $out['xml']);
        $this->assertStringContainsString('<pIBSMun>0.0500</pIBSMun>', $out['xml']);
        $this->assertStringContainsString('<pCBS>10.4000</pCBS>', $out['xml']);
        $this->assertStringNotContainsString('<gRed>', $out['xml']);
        $this->assertSame('0.00', $out['v_ipi']);
        $this->assertMatchesRegularExpression('/<ICMS>.*<\/ICMS><IPI>.*<\/IPI><PIS>/s', $out['xml']);
    }

    public function test_crt3_cst_40_sem_icms(): void
    {
        $this->setupCrt3IpiNt();
        $produto = $this->produto(['cst_icms' => '40']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 3, 'MG', 'SP');
        $out = NfeImpostoSaida::montar($fiscal, $produto, '200.00', false);

        $this->assertSame('0.00', $out['v_icms']);
        $this->assertStringContainsString('ICMS40', $out['xml']);
        $this->assertStringContainsString('<IPI>', $out['xml']);
    }

    public function test_crt3_sem_cst_ipi_bloqueia_imposto(): void
    {
        $produto = $this->produto(['cst_icms' => '00']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 3, 'MG', 'MG');

        $this->expectException(ValidationException::class);
        NfeImpostoSaida::montar($fiscal, $produto, '100.00', true);
    }

    private function setupCrt3IpiNt(): void
    {
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Ltda',
            'crt' => 3,
            'ie' => '123',
            'cep' => '38400440',
            'logradouro' => 'Rua A',
            'uf' => 'MG',
            'ativa' => true,
        ]);
        SetupFiscal::query()->create([
            'status' => 'ATIVO',
            'vigente_de' => now()->toDateString(),
            'crt' => 3,
            'operacao' => 'VENDA_REV',
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'cst_icms' => '00',
            'icms_modo' => 'tributado',
            'aliquota_icms_interna' => '12.0000',
            'aliquota_icms_interestadual' => '12.0000',
            'cst_pis' => '01',
            'cst_cofins' => '01',
            'pis_cofins_modo' => 'nao_cumulativo',
            'aliquota_pis' => '1.6500',
            'aliquota_cofins' => '7.6500',
            'ipi_modo' => 'nao_tributado',
            'cst_ipi' => '53',
            'c_enq' => '999',
            'cst_cbs' => '000',
            'cclass_trib' => '000001',
            'ativado_em' => now(),
        ]);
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
