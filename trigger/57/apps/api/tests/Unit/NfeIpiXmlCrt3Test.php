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
use App\Services\Fiscal\NfeSaidaService;
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * CRT 3: grupo IPI não tributado. Totais da NF iguais ao comercial enquanto vIPI = 0.
 * CST 53 / cEnq 999 são fixture do parecer de teste, não default do ERP.
 */
class NfeIpiXmlCrt3Test extends TestCase
{
    use RefreshDatabase;

    public function test_xml_crt3_ipi_nt_nao_altera_vnf(): void
    {
        [$fat, $empresa, $dest] = $this->seedFatCrt3();

        $built = app(NfeXmlBuilderLite::class)->montar($empresa, $dest, $fat, [
            'serie' => 1,
            'numero' => 31,
        ], 2);

        $xml = $built['xml'];
        $this->assertStringContainsString('<CRT>3</CRT>', $xml);
        $this->assertStringContainsString('<IPI><cEnq>999</cEnq><IPINT><CST>53</CST></IPINT></IPI>', $xml);
        $this->assertStringContainsString('<vIPI>0.00</vIPI>', $xml);
        $this->assertMatchesRegularExpression('/<vProd>100\.00<\/vProd>.*<vNF>100\.00<\/vNF>/s', $xml);
        $this->assertStringContainsString('<vPag>100.00</vPag>', $xml);
        $this->assertStringContainsString('<pCBS>10.4000</pCBS>', $xml);
        $this->assertStringContainsString('<vItem>100.00</vItem>', $xml);
        $this->assertStringContainsString('<vNFTot>100.00</vNFTot>', $xml);

        $dfs = $fat->dfs;
        $dfs->status = 'AUTORIZADO';
        $dfs->ambiente = 'local-lab';
        $dfs->chave_acesso = str_repeat('3', 44);
        $dfs->numero = 31;
        $dfs->serie = 1;
        $dfs->autorizado_em = now();
        $dfs->payload_preview = ['origem' => 'LAB', 'protocolo' => 'LAB000000031'];
        $dfs->save();

        $dto = app(NfeSaidaService::class)->danfeParaExibicao($fat->fresh());
        $this->assertSame('0.00', $dto['impostos']['v_ipi']);
        $this->assertSame('100.00', $dto['impostos']['v_nf']);
        $this->assertSame('0.00', $dto['itens'][0]['v_ipi']);
        $this->assertSame('100.00', (string) $fat->fresh()->total);
    }

    /**
     * @return array{0: Faturamento, 1: Empresa, 2: Parceiro}
     */
    private function seedFatCrt3(): array
    {
        $user = User::factory()->create();
        $empresa = Empresa::query()->create([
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
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-IPI',
            'documento' => '12345678901',
            'nome' => 'Cliente IPI',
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
        $produto = Produto::query()->create([
            'codigo' => 'PRD-IPI',
            'descricao' => 'Produto IPI',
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
            'codigo' => 'FAT-IPI',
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
            'codigo' => 'DFS-IPI',
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);
        $fat->titulos()->create([
            'codigo' => 'TIT-IPI',
            'parceiro_id' => $cliente->id,
            'origem' => 'FATURA',
            'parcela' => 1,
            'parcelas_total' => 1,
            'valor' => $venda->total,
            'vencimento' => now()->toDateString(),
            'status' => 'ABERTO',
        ]);

        return [$fat->fresh(['venda.itens.produto', 'dfs', 'titulos', 'cliente']), $empresa, $cliente];
    }
}
