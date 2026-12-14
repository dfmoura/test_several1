<?php

namespace Tests\Unit;

use App\Models\DocumentoEntrada;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\ProdutoFornecedorCodigo;
use App\Models\User;
use App\Services\Entrada\EntradaDanfeService;
use App\Services\Entrada\EntradaPreparacaoService;
use App\Services\Produtos\ProdutoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ignorar / reabrir / de-para — sem SEFAZ, sem MOV.
 */
class EntradaPreparacaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_danfe_da_entrada_le_xml_no_modelo_da_emissao(): void
    {
        $xml = <<<'XML'
<?xml version="1.0" encoding="UTF-8"?>
<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">
  <NFe>
    <infNFe Id="NFe35241111222333000181550010000004561234567890" versao="4.00">
      <ide>
        <natOp>Venda de mercadoria</natOp>
        <serie>1</serie>
        <nNF>456</nNF>
        <dhEmi>2026-11-13T10:00:00-03:00</dhEmi>
        <tpNF>1</tpNF>
        <tpAmb>1</tpAmb>
      </ide>
      <emit>
        <CNPJ>11222333000181</CNPJ>
        <xNome>FORNECEDOR LAB LITERP LTDA</xNome>
        <enderEmit><xLgr>Rua do Fornecedor</xLgr><nro>100</nro><xBairro>Centro</xBairro><xMun>SAO PAULO</xMun><UF>SP</UF><CEP>01001000</CEP></enderEmit>
        <IE>123456789012</IE>
      </emit>
      <dest>
        <CNPJ>67944764000106</CNPJ>
        <xNome>DESTINATARIO LAB</xNome>
        <enderDest><xLgr>Rua Francisco Sales</xLgr><nro>S/N</nro><xBairro>Osvaldo Rezende</xBairro><xMun>UBERLANDIA</xMun><UF>MG</UF><CEP>38400440</CEP></enderDest>
      </dest>
      <det nItem="1">
        <prod>
          <cProd>SKU-FORN-001</cProd>
          <xProd>Produto Revenda Lab A</xProd>
          <NCM>84713012</NCM>
          <CFOP>6102</CFOP>
          <uCom>UN</uCom>
          <qCom>10.0000</qCom>
          <vUnCom>150.0000000000</vUnCom>
          <vProd>1500.00</vProd>
        </prod>
      </det>
      <det nItem="2">
        <prod>
          <cProd>SKU-FORN-002</cProd>
          <xProd>Produto Revenda Lab B</xProd>
          <NCM>85285200</NCM>
          <CFOP>6102</CFOP>
          <uCom>UN</uCom>
          <qCom>5.0000</qCom>
          <vUnCom>200.0000000000</vUnCom>
          <vProd>1000.00</vProd>
        </prod>
      </det>
      <total>
        <ICMSTot>
          <vBC>0.00</vBC>
          <vICMS>0.00</vICMS>
          <vProd>2500.00</vProd>
          <vNF>2500.00</vNF>
        </ICMSTot>
      </total>
    </infNFe>
  </NFe>
  <protNFe><infProt><nProt>135260000000001</nProt><chNFe>35241111222333000181550010000004561234567890</chNFe></infProt></protNFe>
</nfeProc>
XML;

        $danfe = app(EntradaDanfeService::class)->deXml($xml);
        $this->assertSame(456, $danfe['numero']);
        $this->assertSame('FORNECEDOR LAB LITERP LTDA', $danfe['emitente']['nome']);
        $this->assertSame('Produto Revenda Lab A', $danfe['itens'][0]['descricao']);
        $this->assertCount(2, $danfe['itens']);
        $this->assertSame('2500.00', $danfe['totais']['nf']);
        $this->assertSame('35241111222333000181550010000004561234567890', $danfe['chave']);
    }

    public function test_ignorar_e_reabrir_documento_na_caixa(): void
    {
        $user = User::factory()->create();
        $doc = DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-90001',
            'tipo' => 'NFE',
            'chave' => str_repeat('1', 44),
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'preview' => [
                'emitente' => ['nome' => 'ACME', 'documento' => '12345678000199'],
                'itens' => [],
            ],
            'warnings' => [],
        ]);

        $svc = $this->app->make(EntradaPreparacaoService::class);
        $ignored = $svc->ignorar($doc, $user);
        $this->assertSame('IGNORADO', $ignored->status);

        $reaberto = $svc->reabrir($ignored, $user);
        $this->assertSame('NA_CAIXA', $reaberto->status);
    }

    public function test_vincular_produto_existente_cria_de_para(): void
    {
        $fornecedor = Parceiro::query()->create([
            'codigo' => 'FOR-900',
            'documento' => '12345678000199',
            'nome' => 'Fornecedor Lab',
            'papel' => 'FORNECEDOR',
            'ativo' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-90001',
            'descricao' => 'SKU já existente',
            'ncm' => '48114110',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);

        $svc = $this->app->make(ProdutoService::class);
        $out = $svc->resolverDoItemXml(
            $fornecedor,
            [
                'n_item' => 1,
                'c_prod' => 'ABC-1',
                'x_prod' => 'Bobina',
                'ncm' => '48114110',
                'u_com' => 'UN',
            ],
            true,
            $produto->id,
        );

        $this->assertFalse($out['criado']);
        $this->assertTrue($out['vinculado']);
        $this->assertSame($produto->id, $out['produto']->id);
        $this->assertDatabaseHas('produto_fornecedor_codigos', [
            'parceiro_id' => $fornecedor->id,
            'produto_id' => $produto->id,
            'c_prod' => 'ABC-1',
        ]);
        $this->assertSame(1, ProdutoFornecedorCodigo::query()->count());
        $this->assertSame(1, Produto::query()->count());
    }
}
