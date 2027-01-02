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
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class NfeSimplesXmlCrt1Test extends TestCase
{
    use RefreshDatabase;

    public function test_xml_crt1_janeiro_permanece_sem_ibscbs(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-15 10:00:00', 'America/Sao_Paulo'));
        [$fat, $empresa, $dest] = $this->seedFatCrt1(false);

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $dest, $fat, [
            'serie' => 1,
            'numero' => 41,
        ], 2)['xml'];

        $this->assertStringContainsString('<CRT>1</CRT>', $xml);
        $this->assertStringContainsString('<CSOSN>102</CSOSN>', $xml);
        $this->assertStringNotContainsString('IBSCBS', $xml);
        $this->assertStringNotContainsString('cAtivSN', $xml);
        $this->assertStringNotContainsString('gTribSN', $xml);
        $this->assertMatchesRegularExpression('/<vProd>100\.00<\/vProd>.*<vNF>100\.00<\/vNF>/s', $xml);
        Carbon::setTestNow();
    }

    public function test_xml_crt1_marco_exige_setup_completo(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));
        [$fat, $empresa, $dest] = $this->seedFatCrt1(false);

        $this->expectException(ValidationException::class);
        try {
            app(NfeXmlBuilderLite::class)->montar($empresa, $dest, $fat, [
                'serie' => 1,
                'numero' => 42,
            ], 2);
        } finally {
            Carbon::setTestNow();
        }
    }

    public function test_xml_crt1_marco_emite_gtribsn_sem_alterar_vnf(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));
        [$fat, $empresa, $dest] = $this->seedFatCrt1(true);

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $dest, $fat, [
            'serie' => 1,
            'numero' => 43,
        ], 2)['xml'];

        $this->assertStringContainsString('<cAtivSN>01</cAtivSN>', $xml);
        $this->assertStringContainsString('<CST>000</CST>', $xml);
        $this->assertStringContainsString('<cClassTrib>000001</cClassTrib>', $xml);
        $this->assertStringContainsString('<gTribSN>', $xml);
        $this->assertStringContainsString('<pIBSSN>0.0068</pIBSSN>', $xml);
        $this->assertStringContainsString('<pCBSSN>0.6132</pCBSSN>', $xml);
        $this->assertStringNotContainsString('<gIBSCBS>', $xml);
        $this->assertStringNotContainsString('<pCBS>10.4000</pCBS>', $xml);
        $this->assertMatchesRegularExpression('/<vProd>100\.00<\/vProd>.*<vNF>100\.00<\/vNF>/s', $xml);
        $this->assertStringContainsString('<vPag>100.00</vPag>', $xml);
        $this->assertStringContainsString('<vNFTot>100.00</vNFTot>', $xml);
        $this->assertSame('100.00', (string) $fat->fresh()->total);
        Carbon::setTestNow();
    }

    public function test_xml_crt4_marco_continua_sem_ibscbs(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-03-01 10:00:00', 'America/Sao_Paulo'));
        [$fat, $empresa, $dest] = $this->seedFatCrt1(false, 4);

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $dest, $fat, [
            'serie' => 1,
            'numero' => 44,
        ], 2)['xml'];

        $this->assertStringContainsString('<CRT>4</CRT>', $xml);
        $this->assertStringNotContainsString('IBSCBS', $xml);
        $this->assertStringNotContainsString('cAtivSN', $xml);
        Carbon::setTestNow();
    }

    /**
     * @return array{0: Faturamento, 1: Empresa, 2: Parceiro}
     */
    private function seedFatCrt1(bool $completoMarco, int $crt = 1): array
    {
        $user = User::factory()->create();
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-SN',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Simples',
            'nome_fantasia' => 'Lab SN',
            'crt' => $crt,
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
        $setup = [
            'status' => 'ATIVO',
            'vigente_de' => now()->toDateString(),
            'crt' => $crt,
            'operacao' => 'VENDA_REV',
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'csosn' => '102',
            'icms_modo' => 'csosn',
            'cst_pis' => '07',
            'cst_cofins' => '07',
            'pis_cofins_modo' => 'simples',
            'ipi_modo' => 'nao_tributado',
            'ativado_em' => now(),
        ];
        if ($completoMarco) {
            $setup['cst_cbs'] = '000';
            $setup['cclass_trib'] = '000001';
            $setup['c_ativ_sn'] = '01';
            $setup['aliquota_ibs_sn'] = '0.0068';
            $setup['aliquota_cbs_sn'] = '0.6132';
        }
        SetupFiscal::query()->create($setup);
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-SN',
            'documento' => '12345678901',
            'nome' => 'Cliente SN',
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
            'codigo' => 'FAT-SN',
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
            'codigo' => 'DFS-SN',
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);
        $fat->titulos()->create([
            'codigo' => 'TIT-SN',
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
