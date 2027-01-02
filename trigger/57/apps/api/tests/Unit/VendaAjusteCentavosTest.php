<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Services\Fiscal\NfeSaidaService;
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VendaAjusteCentavosTest extends TestCase
{
    use RefreshDatabase;

    public function test_ajuste_de_um_centavo_entra_no_total_e_na_nfe(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $empresa = $this->empresa();
        $svc = app(VendaService::class);

        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'ajuste' => '0.01',
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '11000',
                'preco_unitario' => '0.109090',
            ]],
        ], $user);

        $this->assertSame('1199.99', (string) $venda->itens->first()->total);
        $this->assertSame('0.01', $venda->ajusteValor());
        $this->assertSame('1200.00', (string) $venda->total);

        $venda = $svc->atualizar($venda, ['ajuste' => '-0.02']);
        $this->assertSame('-0.02', $venda->ajusteValor());
        $this->assertSame('1199.97', (string) $venda->total);

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-AJ',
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
            'codigo' => 'DFS-AJ',
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);
        $fat->load(['venda.itens.produto', 'dfs']);

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $cliente, $fat, [
            'serie' => 1,
            'numero' => 7,
        ], 2)['xml'];

        $this->assertStringContainsString('<vProd>1199.99</vProd>', $xml);
        $this->assertStringContainsString('<vDesc>0.02</vDesc>', $xml);
        $this->assertStringContainsString('<vOutro>0.00</vOutro>', $xml);
        $this->assertStringContainsString('<vNF>1199.97</vNF>', $xml);
        $this->assertStringContainsString('<vPag>1199.97</vPag>', $xml);

        $dfs = $fat->dfs;
        $dfs->status = 'AUTORIZADO';
        $dfs->ambiente = 'local-lab';
        $dfs->chave_acesso = str_repeat('1', 44);
        $dfs->numero = 7;
        $dfs->serie = 1;
        $dfs->autorizado_em = now();
        $dfs->payload_preview = ['origem' => 'LAB', 'protocolo' => 'LAB000000007'];
        $dfs->save();

        $dto = app(NfeSaidaService::class)->danfeParaExibicao($fat->fresh());
        $this->assertSame('0.02', $dto['impostos']['v_desc']);
        $this->assertSame('0.00', $dto['impostos']['v_outro']);
        $this->assertSame('1199.97', $dto['impostos']['v_nf']);
    }

    public function test_ajuste_positivo_vai_para_outras_despesas(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $empresa = $this->empresa();
        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'ajuste' => '0.01',
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-AJ2',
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
            'codigo' => 'DFS-AJ2',
            'tipo' => 'NFE',
            'status' => 'PLANEJADO',
            'ambiente' => 'local',
        ]);

        $xml = app(NfeXmlBuilderLite::class)->montar($empresa, $cliente, $fat->fresh(['venda.itens.produto', 'dfs']), [
            'serie' => 1,
            'numero' => 8,
        ], 2)['xml'];

        $this->assertSame('100.01', (string) $venda->total);
        $this->assertStringContainsString('<vOutro>0.01</vOutro>', $xml);
        $this->assertStringContainsString('<vNF>100.01</vNF>', $xml);
        $this->assertMatchesRegularExpression('/<det nItem="1">.*<vOutro>0\.01<\/vOutro><indTot>/s', $xml);
    }

    public function test_ajuste_acima_de_noventa_e_nove_centavos_e_recusado(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();

        $this->expectException(ValidationException::class);
        app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'ajuste' => '1.00',
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '10',
                'preco_unitario' => '1.00',
            ]],
        ], $user);
    }

    public function test_venda_sem_ajuste_mantem_total_dos_itens(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $this->assertSame('0.00', $venda->ajusteValor());
        $this->assertSame('100.00', (string) $venda->total);
    }

    /**
     * @return array{0: User, 1: Parceiro, 2: Produto}
     */
    private function seedBase(): array
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-AJ',
            'documento' => '12345678901',
            'nome' => 'Cliente Ajuste',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'RJ',
            'cep' => '20040002',
            'municipio_ibge' => '3304557',
            'ind_ie_dest' => 9,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-AJ',
            'descricao' => 'BOPP',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        EstoqueSaldo::query()->create([
            'produto_id' => $produto->id,
            'qtde' => '20000',
            'custo_medio' => '0.05',
        ]);

        return [$user, $cliente, $produto];
    }

    private function empresa(): Empresa
    {
        return Empresa::query()->create([
            'codigo' => 'EMP-AJ',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Ltda',
            'nome_fantasia' => 'Lab',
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
}
