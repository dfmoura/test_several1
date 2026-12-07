<?php

namespace Tests\Unit;

use App\Models\Modelo;
use App\Models\Produto;
use App\Support\ModeloRotulo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class ModeloRotuloTest extends TestCase
{
    use RefreshDatabase;

    public function test_inf_ad_prod_com_modelo_e_composicao(): void
    {
        $txt = ModeloRotulo::infAdProd('BOPP Brilho', '2 rolos × 1000');
        $this->assertSame('MODELO BOPP Brilho. 2 rolos × 1000', $txt);
    }

    public function test_inf_ad_prod_so_modelo_quando_sem_rolos(): void
    {
        $txt = ModeloRotulo::infAdProd('Hot Stamping', null);
        $this->assertSame('MODELO Hot Stamping', $txt);
    }

    public function test_inf_ad_prod_vazio_sem_modelo_nem_composicao(): void
    {
        $this->assertSame('', ModeloRotulo::infAdProd(null, null));
        $this->assertSame('', ModeloRotulo::infAdProd('  ', ''));
    }

    public function test_nome_do_produto_com_modelo(): void
    {
        $modelo = Modelo::query()->create([
            'codigo' => 'MOD-00001',
            'nome' => 'Fosco',
            'nome_normalizado' => 'FOSCO',
            'ativo' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-00001',
            'descricao' => 'Bobina',
            'modelo_id' => $modelo->id,
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);

        $this->assertSame('Fosco', ModeloRotulo::nome($produto));
        $this->assertNull(ModeloRotulo::nome(null));
    }

    public function test_nome_da_linha_prefere_modelo_do_rolo(): void
    {
        $default = Modelo::query()->create([
            'codigo' => 'MOD-00010',
            'nome' => 'Default SKU',
            'nome_normalizado' => 'DEFAULT SKU',
            'ativo' => true,
        ]);
        $amora = Modelo::query()->create([
            'codigo' => 'MOD-00011',
            'nome' => 'HYPE DRINK AMORA',
            'nome_normalizado' => 'HYPE DRINK AMORA',
            'ativo' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-00010',
            'descricao' => 'Bobina',
            'modelo_id' => $default->id,
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        $vol = new \App\Models\EstoqueVolume([
            'codigo' => 'VOL-M-1',
            'produto_id' => $produto->id,
            'modelo_id' => $amora->id,
            'qtde' => '1000',
            'status' => 'DISPONIVEL',
        ]);
        $vol->setRelation('modelo', $amora);

        $this->assertSame('HYPE DRINK AMORA', ModeloRotulo::nomeDaLinha($produto, [$vol]));
        $this->assertSame('Default SKU', ModeloRotulo::nomeDaLinha($produto, []));
    }
}
