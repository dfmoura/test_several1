<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Services\Fiscal\NfePesoExpedicao;
use App\Services\Fiscal\NfeVolumeNumeracao;
use App\Services\Fiscal\NfeVolumesTransporte;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class NfePesoExpedicaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_numeracao_uma_e_varias_caixas(): void
    {
        $this->assertSame('1', NfeVolumeNumeracao::nVol([], 1));
        $this->assertSame('1-3', NfeVolumeNumeracao::nVol([], 3));
        $this->assertSame('CX01-CX03', NfeVolumeNumeracao::nVol([1, 2, 3], 3));
    }

    public function test_peso_2_rolos_1000_e_1_caixa(): void
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-PESO',
            'documento' => '12345678901',
            'nome' => 'Cliente Peso',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'MG',
            'municipio_ibge' => '3170206',
            'ind_ie_dest' => 9,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-PESO',
            'descricao' => 'Etiqueta',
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
            'qtde' => '5000',
            'custo_medio' => '0.09',
        ]);
        $v1 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-P1',
            'produto_id' => $produto->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);
        $v2 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-P2',
            'produto_id' => $produto->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);

        $venda = $this->app->make(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'rolos_por_caixa' => 10,
            'itens' => [[
                'produto_id' => $produto->id,
                'preco_unitario' => '0.10',
                'volume_ids' => [$v1->id, $v2->id],
            ]],
        ], $user);

        $this->assertSame(1, (int) $venda->n_caixas);

        $peso = $this->app->make(NfePesoExpedicao::class)->daVenda($venda, 1);
        // líquido = 2000 × 500 / 1e6 = 1.000
        // tara = 2×0.040 + 1×0.250 = 0.330 → bruto 1.330
        $this->assertSame('1.000', $peso['peso_liquido']);
        $this->assertSame('1.330', $peso['peso_bruto']);

        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-P',
            'cnpj' => '67944764000106',
            'razao_social' => 'Empresa Longa Razao Social Que Quebra',
            'nome_fantasia' => 'RFC ROTULOS & ADESIVOS',
            'crt' => 1,
            'uf' => 'MG',
            'ativa' => true,
        ]);
        $vol = $this->app->make(NfeVolumesTransporte::class)->paraVenda($empresa, $venda);
        $this->assertNotNull($vol);
        $this->assertSame('1', $vol['quantidade']);
        $this->assertSame('CAIXA', $vol['especie']);
        $this->assertSame('1', $vol['numeracao']);
        $this->assertSame('1.000', $vol['peso_liquido']);
        $this->assertSame('1.330', $vol['peso_bruto']);
        // Marca curta, sem quebrar a célula DANFE.
        $this->assertNotNull($vol['marca']);
        $this->assertLessThanOrEqual(NfeVolumesTransporte::MARCA_DANFE_MAX, mb_strlen((string) $vol['marca']));
        $this->assertStringNotContainsString("\n", (string) $vol['marca']);
    }
}
