<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Produto;
use App\Models\SetupFiscal;
use App\Services\Fiscal\ProdutoFiscalResolver;
use App\Services\Fiscal\SetupFiscalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class SetupFiscalResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_crt4_sem_setup_mantem_csosn_102(): void
    {
        $produto = $this->produto(['csosn' => '102']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 4, 'MG', 'MG');

        $this->assertTrue($fiscal['usa_csosn']);
        $this->assertSame('102', $fiscal['csosn']);
        $this->assertSame('07', $fiscal['cst_pis']);
        $this->assertSame('5102', $fiscal['cfop']);
        $this->assertFalse($fiscal['incluir_ipi']);
    }

    public function test_setup_crt4_alimenta_csosn_quando_sku_vazio(): void
    {
        $this->empresa(4);
        app(SetupFiscalService::class)->garantirSeed(Empresa::query()->first());
        $produto = $this->produto(['csosn' => null]);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 4, 'MG', 'SP');

        $this->assertSame('102', $fiscal['csosn']);
        $this->assertSame('6102', $fiscal['cfop']);
        $this->assertSame('07', $fiscal['cst_cofins']);
    }

    public function test_crt2_usa_cst_icms_e_pis_simples(): void
    {
        $produto = $this->produto(['cst_icms' => '00', 'aliquota_icms' => '18.0000']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 2, 'MG', 'MG');

        $this->assertFalse($fiscal['usa_csosn']);
        $this->assertSame('00', $fiscal['cst_icms']);
        $this->assertSame('07', $fiscal['cst_pis']);
        $this->assertSame('07', $fiscal['cst_cofins']);
        $this->assertSame('18.0000', $fiscal['aliquota_icms']);
        $this->assertSame('0.0000', $fiscal['aliquota_pis']);
    }

    public function test_crt3_sem_setup_nao_inventa_aliquota(): void
    {
        $produto = $this->produto(['cst_icms' => '00']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 3, 'MG', 'MG');

        $this->assertSame('0.0000', $fiscal['aliquota_icms']);
        $this->assertSame('0.0000', $fiscal['aliquota_pis']);
    }

    public function test_crt3_setup_ativo_fornece_aliquotas(): void
    {
        $empresa = $this->empresa(3);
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
            'aliquota_icms_interna' => '18.0000',
            'aliquota_icms_interestadual' => '12.0000',
            'cst_pis' => '01',
            'cst_cofins' => '01',
            'pis_cofins_modo' => 'nao_cumulativo',
            'aliquota_pis' => '1.6500',
            'aliquota_cofins' => '7.6000',
            'ipi_modo' => 'nao_tributado',
            'cst_ipi' => '53',
            'c_enq' => '999',
            'cst_cbs' => '000',
            'cclass_trib' => '000001',
            'ativado_em' => now(),
        ]);
        $produto = $this->produto(['cst_icms' => null]);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 3, 'MG', 'MG');

        $this->assertSame('18.0000', $fiscal['aliquota_icms']);
        $this->assertSame('1.6500', $fiscal['aliquota_pis']);
        $this->assertSame('7.6000', $fiscal['aliquota_cofins']);
        $this->assertTrue($fiscal['incluir_ipi']);
        $this->assertSame('53', $fiscal['cst_ipi']);
        $this->assertSame('999', $fiscal['c_enq']);

        $svc = app(SetupFiscalService::class);
        $svc->assertEmissao($empresa);
        $this->assertTrue($svc->apto($empresa));
    }

    public function test_crt3_sem_setup_bloqueia_emissao(): void
    {
        $empresa = $this->empresa(3);
        $this->expectException(ValidationException::class);
        app(SetupFiscalService::class)->assertEmissao($empresa);
    }

    public function test_sku_prevalece_sobre_setup(): void
    {
        $this->empresa(4);
        app(SetupFiscalService::class)->garantirSeed(Empresa::query()->first());
        $produto = $this->produto(['csosn' => '400', 'cfop_saida_padrao' => '5405']);
        $fiscal = ProdutoFiscalResolver::resolverSaida($produto, 4, 'MG', 'MG');

        $this->assertSame('400', $fiscal['csosn']);
        $this->assertSame('5405', $fiscal['cfop']);
    }

    private function empresa(int $crt): Empresa
    {
        return Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Ltda',
            'crt' => $crt,
            'ie' => '123',
            'cep' => '38400440',
            'logradouro' => 'Rua A',
            'uf' => 'MG',
            'ativa' => true,
        ]);
    }

    /**
     * @param  array<string, mixed>  $extra
     */
    private function produto(array $extra = []): Produto
    {
        return Produto::query()->create(array_merge([
            'codigo' => 'PRD-SETUP-'.uniqid(),
            'descricao' => 'Produto setup',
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
