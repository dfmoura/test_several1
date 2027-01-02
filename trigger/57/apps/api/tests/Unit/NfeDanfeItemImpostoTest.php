<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\SetupFiscal;
use App\Models\User;
use App\Models\Venda;
use App\Services\Entrada\EntradaDanfeService;
use App\Services\Fiscal\NfeSaidaService;
use App\Services\Fiscal\NfeXmlItemImposto;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

/**
 * DANFE: colunas de item B.CALC ICMS / Valor ICMS / Valor IPI / alíquotas
 * ecoam o XML. Tag ausente permanece 0,00.
 */
class NfeDanfeItemImpostoTest extends TestCase
{
    use RefreshDatabase;

    public function test_leitor_copia_icms00_e_ipi_trib_do_xml(): void
    {
        $xml = $this->xmlItem(
            '<ICMS><ICMS00><orig>0</orig><CST>00</CST><modBC>3</modBC>'
            .'<vBC>4893.82</vBC><pICMS>12.0000</pICMS><vICMS>587.26</vICMS></ICMS00></ICMS>'
            .'<IPI><cEnq>999</cEnq><IPITrib><CST>50</CST><vBC>4893.82</vBC>'
            .'<pIPI>5.00</pIPI><vIPI>244.69</vIPI></IPITrib></IPI>',
            '4893.82',
            '587.26',
            '244.69',
        );

        $lido = NfeXmlItemImposto::doXml($xml);
        $this->assertSame('4893.82', $lido['itens'][1]['bc_icms']);
        $this->assertSame('587.26', $lido['itens'][1]['v_icms']);
        $this->assertSame('12.0000', $lido['itens'][1]['p_icms']);
        $this->assertSame('244.69', $lido['itens'][1]['v_ipi']);
        $this->assertSame('5.00', $lido['itens'][1]['p_ipi']);
        $this->assertSame('4893.82', $lido['totais']['v_bc_icms']);
        $this->assertSame('587.26', $lido['totais']['v_icms']);
        $this->assertSame('244.69', $lido['totais']['v_ipi']);
    }

    public function test_leitor_zera_csosn_e_ipi_ausente(): void
    {
        $xml = $this->xmlItem(
            '<ICMS><ICMSSN102><orig>0</orig><CSOSN>102</CSOSN></ICMSSN102></ICMS>',
            '0.00',
            '0.00',
            '0.00',
        );

        $lido = NfeXmlItemImposto::doXml($xml);
        $this->assertSame('0.00', $lido['itens'][1]['bc_icms']);
        $this->assertSame('0.00', $lido['itens'][1]['v_icms']);
        $this->assertSame('0.00', $lido['itens'][1]['p_icms']);
        $this->assertSame('0.00', $lido['itens'][1]['v_ipi']);
        $this->assertSame('0.00', $lido['itens'][1]['p_ipi']);
    }

    public function test_danfe_entrada_expoe_aliquotas_do_xml(): void
    {
        $xml = $this->xmlItem(
            '<ICMS><ICMS00><orig>0</orig><CST>00</CST><modBC>3</modBC>'
            .'<vBC>4893.82</vBC><pICMS>12.0000</pICMS><vICMS>587.26</vICMS></ICMS00></ICMS>',
            '4893.82',
            '587.26',
            '0.00',
        );

        $danfe = app(EntradaDanfeService::class)->deXml($xml);
        $this->assertSame('4893.82', $danfe['itens'][0]['bc_icms']);
        $this->assertSame('587.26', $danfe['itens'][0]['v_icms']);
        $this->assertSame('12.0000', $danfe['itens'][0]['p_icms']);
        $this->assertSame('0.00', $danfe['itens'][0]['v_ipi']);
        $this->assertSame('0.00', $danfe['itens'][0]['p_ipi']);
        $this->assertSame('0.00', $danfe['impostos']['v_ipi']);
    }

    public function test_danfe_saida_csosn_zera_colunas_sem_xml(): void
    {
        $fat = $this->seedFatSimples();
        $this->autorizar($fat, 'DFS-TESTIMP1');

        $dto = app(NfeSaidaService::class)->danfeParaExibicao($fat->fresh());
        $this->assertSame('0.00', $dto['itens'][0]['bc_icms']);
        $this->assertSame('0.00', $dto['itens'][0]['v_icms']);
        $this->assertSame('0.0000', $dto['itens'][0]['p_icms']);
        $this->assertSame('0.00', $dto['itens'][0]['v_ipi']);
        $this->assertSame('0.00', $dto['itens'][0]['p_ipi']);
    }

    public function test_danfe_saida_xml_prevalece_sobre_setup_atual(): void
    {
        Storage::fake('local');
        $fat = $this->seedFatCrt3();
        $dfs = $this->autorizar($fat, 'DFS-TESTIMP3');

        $xml = $this->xmlItem(
            '<ICMS><ICMS00><orig>0</orig><CST>00</CST><modBC>3</modBC>'
            .'<vBC>100.00</vBC><pICMS>12.0000</pICMS><vICMS>12.00</vICMS></ICMS00></ICMS>'
            .'<IPI><cEnq>999</cEnq><IPINT><CST>53</CST></IPINT></IPI>',
            '100.00',
            '12.00',
            '0.00',
            'PRD-IMP3',
        );
        $path = 'saidas/DFS-TESTIMP3.xml';
        Storage::disk('local')->put($path, $xml);
        $dfs->payload_preview = array_merge($dfs->payload_preview ?? [], [
            'xml_path' => $path,
            'tem_xml' => true,
        ]);
        $dfs->save();

        $dto = app(NfeSaidaService::class)->danfeParaExibicao($fat->fresh());
        $this->assertSame('100.00', $dto['itens'][0]['bc_icms']);
        $this->assertSame('12.00', $dto['itens'][0]['v_icms']);
        $this->assertSame('12.0000', $dto['itens'][0]['p_icms']);
        $this->assertSame('0.00', $dto['itens'][0]['v_ipi']);
        $this->assertSame('0.00', $dto['itens'][0]['p_ipi']);
        $this->assertSame('100.00', $dto['impostos']['v_bc_icms']);
        $this->assertSame('12.00', $dto['impostos']['v_icms']);
        $this->assertSame('0.00', $dto['impostos']['v_ipi']);
    }

    private function xmlItem(
        string $imposto,
        string $vBc,
        string $vIcms,
        string $vIpi,
        string $cProd = 'SKU-IMP',
    ): string {
        return '<?xml version="1.0" encoding="UTF-8"?>'
            .'<nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .'<NFe><infNFe Id="NFe35241111222333000181550010000004561234567890" versao="4.00">'
            .'<ide><natOp>Venda</natOp><serie>1</serie><nNF>456</nNF>'
            .'<dhEmi>2026-11-13T10:00:00-03:00</dhEmi><tpNF>1</tpNF><tpAmb>1</tpAmb></ide>'
            .'<emit><CNPJ>11222333000181</CNPJ><xNome>FORNECEDOR LAB</xNome>'
            .'<enderEmit><xLgr>Rua</xLgr><nro>1</nro><xBairro>Centro</xBairro>'
            .'<xMun>SAO PAULO</xMun><UF>SP</UF><CEP>01001000</CEP></enderEmit><IE>123</IE></emit>'
            .'<dest><CNPJ>67944764000106</CNPJ><xNome>DEST</xNome>'
            .'<enderDest><xLgr>Rua</xLgr><nro>2</nro><xBairro>Centro</xBairro>'
            .'<xMun>UBERLANDIA</xMun><UF>MG</UF><CEP>38400440</CEP></enderDest></dest>'
            .'<det nItem="1"><prod><cProd>'.$cProd.'</cProd><xProd>Item imposto</xProd>'
            .'<NCM>39191090</NCM><CFOP>5102</CFOP><uCom>UN</uCom><qCom>1.0000</qCom>'
            .'<vUnCom>100.0000</vUnCom><vProd>100.00</vProd></prod>'
            .'<imposto>'.$imposto.'</imposto></det>'
            .'<total><ICMSTot><vBC>'.$vBc.'</vBC><vICMS>'.$vIcms.'</vICMS>'
            .'<vProd>100.00</vProd><vIPI>'.$vIpi.'</vIPI><vNF>100.00</vNF></ICMSTot></total>'
            .'</infNFe></NFe>'
            .'<protNFe><infProt><nProt>135260000000001</nProt>'
            .'<chNFe>35241111222333000181550010000004561234567890</chNFe></infProt></protNFe>'
            .'</nfeProc>';
    }

    private function autorizar(Faturamento $fat, string $codigoDfs): \App\Models\DocumentoFiscalSaida
    {
        $dfs = $fat->dfs;
        $dfs->codigo = $codigoDfs;
        $dfs->status = 'AUTORIZADO';
        $dfs->ambiente = 'local-lab';
        $dfs->chave_acesso = str_repeat('1', 44);
        $dfs->numero = 99;
        $dfs->serie = 1;
        $dfs->autorizado_em = now();
        $dfs->payload_preview = ['origem' => 'LAB', 'protocolo' => 'LAB000000099'];
        $dfs->save();

        return $dfs->fresh();
    }

    private function seedFatSimples(): Faturamento
    {
        $user = User::factory()->create();
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Simples',
            'nome_fantasia' => 'Lab SN',
            'crt' => 1,
            'ie' => '123456789',
            'cep' => '38400440',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Uberlandia',
            'municipio_ibge' => '3170206',
            'uf' => 'MG',
            'ativa' => true,
        ]);
        $cliente = $this->cliente('CLI-SN');
        $produto = Produto::query()->create([
            'codigo' => 'PRD-SN',
            'descricao' => 'Produto SN',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'csosn' => '102',
            'cfop_saida_padrao' => '5102',
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        EstoqueSaldo::query()->create([
            'produto_id' => $produto->id,
            'qtde' => '5000',
            'custo_medio' => '0.05',
        ]);

        return $this->faturar($user, $cliente, $produto, 'FAT-SN', 'DFS-SN');
    }

    private function seedFatCrt3(): Faturamento
    {
        $user = User::factory()->create();
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Regime Normal',
            'nome_fantasia' => 'Lab RN',
            'crt' => 3,
            'ie' => '123456789',
            'cep' => '38400440',
            'logradouro' => 'Rua A',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Uberlandia',
            'municipio_ibge' => '3170206',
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
        $cliente = $this->cliente('CLI-RN');
        $produto = Produto::query()->create([
            'codigo' => 'PRD-IMP3',
            'descricao' => 'Produto RN',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'cst_icms' => '00',
            'aliquota_icms' => '18.0000',
            'aliquota_pis' => '1.6500',
            'aliquota_cofins' => '7.6000',
            'cfop_saida_padrao' => '5102',
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        EstoqueSaldo::query()->create([
            'produto_id' => $produto->id,
            'qtde' => '5000',
            'custo_medio' => '0.05',
        ]);

        return $this->faturar($user, $cliente, $produto, 'FAT-RN', 'DFS-RN');
    }

    private function cliente(string $codigo): Parceiro
    {
        return Parceiro::query()->create([
            'codigo' => $codigo,
            'documento' => '12345678901',
            'nome' => 'Cliente DANFE',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'MG',
            'cep' => '38400440',
            'logradouro' => 'Rua B',
            'numero' => '2',
            'bairro' => 'Centro',
            'municipio' => 'Uberlandia',
            'municipio_ibge' => '3170206',
            'ind_ie_dest' => 9,
        ]);
    }

    private function faturar(User $user, Parceiro $cliente, Produto $produto, string $fatCod, string $dfsCod): Faturamento
    {
        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '10',
                'preco_unitario' => '10.00',
            ]],
        ], $user);

        $fat = Faturamento::query()->create([
            'codigo' => $fatCod,
            'venda_id' => $venda->id,
            'parceiro_id' => $cliente->id,
            'status' => 'CONFIRMADO',
            'total' => $venda->total,
            'parcelas' => 1,
            'dias_primeira' => 0,
            'confirmado_em' => now(),
            'confirmado_by' => $user->id,
        ]);
        $fat->dfs()->create([
            'codigo' => $dfsCod,
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);
        $fat->titulos()->create([
            'codigo' => 'TIT-'.$fatCod,
            'parceiro_id' => $cliente->id,
            'origem' => 'FATURA',
            'parcela' => 1,
            'parcelas_total' => 1,
            'valor' => $venda->total,
            'vencimento' => now()->toDateString(),
            'status' => 'ABERTO',
        ]);

        return $fat->fresh(['venda.itens.produto', 'dfs', 'titulos', 'cliente']);
    }
}
