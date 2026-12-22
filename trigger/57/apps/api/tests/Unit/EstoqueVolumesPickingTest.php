<?php

namespace Tests\Unit;

use App\Http\Controllers\EstoqueController;
use App\Models\EstoqueVolume;
use App\Models\Produto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Tests\TestCase;

/**
 * Picking de venda precisa listar todos os rolos livres — limit curto escondia modelos antigos.
 */
class EstoqueVolumesPickingTest extends TestCase
{
    use RefreshDatabase;

    public function test_livre_picking_nao_corta_rolos_antigos_alem_de_200(): void
    {
        $produto = Produto::query()->create([
            'codigo' => 'PRD-PICK-LIM',
            'descricao' => 'SKU picking',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);

        $rows = [];
        for ($i = 1; $i <= 210; $i++) {
            $rows[] = [
                'codigo' => sprintf('VOL-PICK-%04d', $i),
                'produto_id' => $produto->id,
                'modelo_id' => null,
                'qtde' => '1000.000000',
                'status' => 'DISPONIVEL',
                'created_at' => now(),
                'updated_at' => now(),
            ];
        }
        EstoqueVolume::query()->insert($rows);

        $ctrl = $this->app->make(EstoqueController::class);

        $browse = $ctrl->volumes(Request::create('/api/v1/estoque/volumes', 'GET', [
            'status' => 'DISPONIVEL',
        ]))->getData(true);
        $this->assertCount(200, $browse['volumes']);

        $picking = $ctrl->volumes(Request::create('/api/v1/estoque/volumes', 'GET', [
            'status' => 'DISPONIVEL',
            'livre_picking' => '1',
        ]))->getData(true);
        $this->assertCount(210, $picking['volumes']);
        $this->assertSame('VOL-PICK-0001', $picking['volumes'][0]['codigo']);
        $this->assertSame('VOL-PICK-0210', $picking['volumes'][209]['codigo']);
    }
}
