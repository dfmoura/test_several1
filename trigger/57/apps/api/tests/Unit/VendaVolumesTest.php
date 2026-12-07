<?php

namespace Tests\Unit;

use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BL-023 — venda por picking de rolos; qtde = Σ etiquetas.
 */
class VendaVolumesTest extends TestCase
{
    use RefreshDatabase;

    public function test_criar_venda_por_rolos_soma_etiquetas_e_sugere_caixas(): void
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-1',
            'documento' => '12345678901',
            'nome' => 'Cliente Lab',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'uf' => 'MG',
            'municipio_ibge' => '3170206',
            'ind_ie_dest' => 9,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-VEND-1',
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
            'qtde' => '3500',
            'custo_medio' => '0.09',
        ]);
        $v1 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-00001',
            'produto_id' => $produto->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);
        $v2 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-00002',
            'produto_id' => $produto->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);
        $v3 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-00003',
            'produto_id' => $produto->id,
            'qtde' => '500',
            'status' => 'DISPONIVEL',
        ]);

        $svc = $this->app->make(VendaService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'rolos_por_caixa' => 2,
            'itens' => [[
                'produto_id' => $produto->id,
                'preco_unitario' => '0.10',
                'volume_ids' => [$v1->id, $v2->id, $v3->id],
            ]],
        ], $user);

        $this->assertSame('RASCUNHO', $venda->status);
        $this->assertSame('2500.000000', (string) $venda->itens->first()->qtde);
        $this->assertSame(3, $venda->itens->first()->volumesVinculo->count());
        $this->assertSame(2, (int) $venda->n_caixas); // ceil(3/2)
        $this->assertSame('250.00', (string) $venda->total);

        $venda = $svc->confirmar($venda, $user);
        $this->assertSame('CONFIRMADA', $venda->status);
        $this->assertSame(3, EstoqueVolume::query()->where('status', 'RESERVADO')->count());

        $cancelada = $svc->cancelar($venda, $user);
        $this->assertSame('CANCELADA', $cancelada->status);
        $this->assertSame(3, EstoqueVolume::query()->where('status', 'DISPONIVEL')->count());
        $this->assertSame(0, $cancelada->itens->first()->volumesVinculo->count());

        // Regressão: após cancelar, os mesmos rolos podem ir para nova venda (unique livre).
        $venda2 = $svc->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'preco_unitario' => '0.10',
                'volume_ids' => [$v1->id, $v2->id],
            ]],
        ], $user);
        $this->assertSame('2000.000000', (string) $venda2->itens->first()->qtde);
        $this->assertSame(2, $venda2->itens->first()->volumesVinculo->count());
    }

    public function test_venda_flat_sem_volumes_permanece(): void
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-2',
            'documento' => '98765432100',
            'nome' => 'Cliente Flat',
            'papel' => 'CLIENTE',
            'ativo' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-FLAT',
            'descricao' => 'Item',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        EstoqueSaldo::query()->create(['produto_id' => $produto->id, 'qtde' => '100', 'custo_medio' => '1']);

        $venda = $this->app->make(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '10',
                'preco_unitario' => '2',
            ]],
        ], $user);

        $this->assertSame('10.000000', (string) $venda->itens->first()->qtde);
        $this->assertSame(0, $venda->itens->first()->volumesVinculo->count());
        $this->assertNull($venda->n_caixas);
    }

    /** Mesmo SKU · modelos distintos em linhas separadas (ADR_016 eco em Vendas). */
    public function test_mesmo_sku_modelos_distintos_em_linhas_separadas(): void
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-MOD',
            'documento' => '11122233344',
            'nome' => 'Cliente Modelos',
            'papel' => 'CLIENTE',
            'ativo' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-MULTI-MOD',
            'descricao' => 'HYPE',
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
            'qtde' => '2000',
            'custo_medio' => '0.10',
        ]);
        $amora = \App\Models\Modelo::query()->create([
            'codigo' => 'MOD-AMORA',
            'nome' => 'AMORA',
            'nome_normalizado' => 'AMORA',
            'ativo' => true,
        ]);
        $abacaxi = \App\Models\Modelo::query()->create([
            'codigo' => 'MOD-ABACAXI',
            'nome' => 'ABACAXI',
            'nome_normalizado' => 'ABACAXI',
            'ativo' => true,
        ]);
        $v1 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-AMORA',
            'produto_id' => $produto->id,
            'modelo_id' => $amora->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);
        $v2 = EstoqueVolume::query()->create([
            'codigo' => 'VOL-ABACAXI',
            'produto_id' => $produto->id,
            'modelo_id' => $abacaxi->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);

        $venda = $this->app->make(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [
                [
                    'produto_id' => $produto->id,
                    'preco_unitario' => '0.10',
                    'volume_ids' => [$v1->id],
                ],
                [
                    'produto_id' => $produto->id,
                    'preco_unitario' => '0.12',
                    'volume_ids' => [$v2->id],
                ],
            ],
        ], $user);

        $this->assertCount(2, $venda->itens);
        $this->assertSame('1000.000000', (string) $venda->itens[0]->qtde);
        $this->assertSame('1000.000000', (string) $venda->itens[1]->qtde);
        $this->assertSame(1, $venda->itens[0]->volumesVinculo->count());
        $this->assertSame(1, $venda->itens[1]->volumesVinculo->count());
    }
}
