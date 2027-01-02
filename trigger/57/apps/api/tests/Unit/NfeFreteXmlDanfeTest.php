<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Fiscal\NfeSaidaService;
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use App\Services\Frete\FreteTransportadoras;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BL-030 — frete TERCEIROS no XML (vFrete/transp) e no DANFE (Valor do frete / Transportador).
 */
class NfeFreteXmlDanfeTest extends TestCase
{
    use RefreshDatabase;

    public function test_xml_e_danfe_refletem_frete_terceiros(): void
    {
        [$fat, $empresa, $dest] = $this->seedFatComFrete();

        $built = app(NfeXmlBuilderLite::class)->montar($empresa, $dest, $fat, [
            'serie' => 1,
            'numero' => 99,
        ], 2);

        $xml = $built['xml'];
        $this->assertStringContainsString('<vFrete>18.61</vFrete>', $xml);
        $this->assertStringNotContainsString('<IPI>', $xml);
        $this->assertStringContainsString('<vIPI>0.00</vIPI>', $xml);
        $this->assertMatchesRegularExpression('/<vProd>100\.00<\/vProd>.*<vFrete>18\.61<\/vFrete>.*<vNF>118\.61<\/vNF>/s', $xml);
        $this->assertStringContainsString('<modFrete>0</modFrete>', $xml);
        $this->assertStringContainsString('<CNPJ>34028316000103</CNPJ>', $xml);
        $this->assertStringContainsString('<xNome>EMPRESA BRASILEIRA DE CORREIOS E TELEGRAFOS</xNome>', $xml);
        $this->assertStringContainsString('<vol>', $xml);
        $this->assertStringContainsString('<qVol>', $xml);
        // Item também leva vFrete (W08-10).
        $this->assertMatchesRegularExpression(
            '/<det nItem="1">.*<vUnTrib>.*<\/vUnTrib><vFrete>18\.61<\/vFrete><indTot>/s',
            $xml
        );

        $dfs = $fat->dfs;
        $dfs->status = 'AUTORIZADO';
        $dfs->ambiente = 'local-lab';
        $dfs->chave_acesso = str_repeat('1', 44);
        $dfs->numero = 99;
        $dfs->serie = 1;
        $dfs->autorizado_em = now();
        $dfs->payload_preview = ['origem' => 'LAB', 'protocolo' => 'LAB000000099'];
        $dfs->save();

        $dto = app(NfeSaidaService::class)->danfeParaExibicao($fat->fresh());
        $this->assertSame('18.61', $dto['impostos']['v_frete']);
        $this->assertSame('100.00', $dto['impostos']['v_prod']);
        $this->assertSame('118.61', $dto['impostos']['v_nf']);
        $this->assertSame('0.00', $dto['impostos']['v_ipi']);
        $this->assertSame('0.00', $dto['itens'][0]['v_ipi']);
        $this->assertSame('0', $dto['transporte']['mod_frete']);
        $this->assertSame('34028316000103', $dto['transporte']['documento']);
        $this->assertStringContainsString('CORREIOS', (string) $dto['transporte']['nome']);
        $this->assertNotEmpty($dto['volumes']);
        $this->assertSame('18.61', $dto['totais']['frete']);
    }

    public function test_retirar_mantem_sem_frete(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $cliente = $this->cliente();
        $produto = $this->produto();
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
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-RF',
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
            'codigo' => 'DFS-RF',
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);
        $fat->load(['venda.itens.produto', 'dfs']);

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $cliente, $fat, [
            'serie' => 1,
            'numero' => 1,
        ], 2)['xml'];

        $this->assertStringContainsString('<vFrete>0.00</vFrete>', $xml);
        $this->assertStringContainsString('<modFrete>9</modFrete>', $xml);
        $this->assertStringNotContainsString('<transporta>', $xml);
    }

    public function test_nome_xml_correios(): void
    {
        $this->assertSame(
            'EMPRESA BRASILEIRA DE CORREIOS E TELEGRAFOS',
            FreteTransportadoras::nomeXml('Correios', 'PAC')
        );
        $this->assertSame('34028316000103', FreteTransportadoras::cnpj('Correios'));
    }

    public function test_xml_e_danfe_frete_manual_com_cnpj_snapshot(): void
    {
        [$fat, $empresa, $dest] = $this->seedFatComFreteManual();

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $dest, $fat, [
            'serie' => 1,
            'numero' => 77,
        ], 2)['xml'];

        $this->assertStringContainsString('<vFrete>42.50</vFrete>', $xml);
        $this->assertStringContainsString('<modFrete>0</modFrete>', $xml);
        $this->assertStringContainsString('<CNPJ>04252011000110</CNPJ>', $xml);
        $this->assertStringContainsString('<xNome>TRANSPORTADORA XYZ LTDA</xNome>', $xml);

        $dfs = $fat->dfs;
        $dfs->status = 'AUTORIZADO';
        $dfs->ambiente = 'local-lab';
        $dfs->chave_acesso = str_repeat('2', 44);
        $dfs->numero = 77;
        $dfs->serie = 1;
        $dfs->autorizado_em = now();
        $dfs->payload_preview = ['origem' => 'LAB', 'protocolo' => 'LAB000000077'];
        $dfs->save();

        $dto = app(NfeSaidaService::class)->danfeParaExibicao($fat->fresh());
        $this->assertSame('42.50', $dto['impostos']['v_frete']);
        $this->assertSame('0', $dto['transporte']['mod_frete']);
        $this->assertSame('04252011000110', $dto['transporte']['documento']);
        $this->assertStringContainsString('TRANSPORTADORA XYZ', (string) $dto['transporte']['nome']);
    }

    /**
     * @return array{0: Faturamento, 1: Empresa, 2: Parceiro}
     */
    private function seedFatComFreteManual(): array
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $cliente = $this->cliente();
        $produto = $this->produto();
        EstoqueSaldo::query()->create([
            'produto_id' => $produto->id,
            'qtde' => '5000',
            'custo_medio' => '0.05',
        ]);

        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'n_caixas' => 1,
            'especie_volume' => 'CAIXA',
            'frete' => [
                'origem' => Venda::FRETE_MANUAL,
                'preco' => '42.50',
                'transportadora' => 'Transportadora XYZ Ltda',
                'transportador_cnpj' => '04252011000110',
            ],
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-FMAN',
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
            'codigo' => 'DFS-FMAN',
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);

        return [$fat->fresh(['venda.itens.produto', 'dfs', 'cliente']), $empresa, $cliente];
    }

    /**
     * @return array{0: Faturamento, 1: Empresa, 2: Parceiro}
     */
    private function seedFatComFrete(): array
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $cliente = $this->cliente();
        $produto = $this->produto();
        EstoqueSaldo::query()->create([
            'produto_id' => $produto->id,
            'qtde' => '5000',
            'custo_medio' => '0.05',
        ]);
        $vol = EstoqueVolume::query()->create([
            'codigo' => 'VOL-NF-F1',
            'produto_id' => $produto->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);

        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'n_caixas' => 1,
            'especie_volume' => 'CAIXA',
            'frete' => [
                'servico_id' => 1,
                'servico_nome' => 'PAC',
                'transportadora' => 'Correios',
                'preco' => '18.61',
                'prazo_dias' => 5,
                'caixa' => [
                    'altura' => 15,
                    'largura' => 15,
                    'comprimento' => 30,
                    'peso_kg' => 1,
                ],
            ],
            'itens' => [[
                'produto_id' => $produto->id,
                'preco_unitario' => '0.10',
                'volume_ids' => [$vol->id],
            ]],
        ], $user);

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-FRETE',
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
            'codigo' => 'DFS-FRETE',
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);
        $fat->titulos()->create([
            'codigo' => 'TIT-FRETE',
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

    private function empresa(): Empresa
    {
        return Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Frete Ltda',
            'nome_fantasia' => 'Lab Frete',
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
    }

    private function cliente(): Parceiro
    {
        return Parceiro::query()->create([
            'codigo' => 'CLI-NF',
            'documento' => '12345678901',
            'nome' => 'Cliente Frete NF',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'RJ',
            'cep' => '20040002',
            'logradouro' => 'Av Rio',
            'numero' => '1',
            'bairro' => 'Centro',
            'municipio' => 'Rio de Janeiro',
            'municipio_ibge' => '3304557',
            'ind_ie_dest' => 9,
        ]);
    }

    private function produto(): Produto
    {
        return Produto::query()->create([
            'codigo' => 'PRD-NF-F',
            'descricao' => 'BOPP Frete',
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
    }
}
