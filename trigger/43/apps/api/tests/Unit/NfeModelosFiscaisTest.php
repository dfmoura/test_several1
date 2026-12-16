<?php

namespace Tests\Unit;

use App\Models\OrdemProducao;
use App\Models\PedidoItem;
use App\Services\Fiscal\NfeModelosFiscais;
use Illuminate\Database\Eloquent\Collection;
use PHPUnit\Framework\TestCase;

class NfeModelosFiscaisTest extends TestCase
{
    public function test_op_com_um_modelo_bom_nao_cai_na_composicao(): void
    {
        $item = new PedidoItem;
        $item->especificacao = [
            'modelos_composicao' => [
                ['ordem' => 1, 'nome' => 'Frente', 'percentual' => 50],
                ['ordem' => 2, 'nome' => 'Verso', 'percentual' => 50],
            ],
        ];
        $op = new OrdemProducao;
        $op->id = 9;
        $op->status = OrdemProducao::STATUS_CONCLUIDA;
        $op->resultado_modelos = [
            ['ordem' => 1, 'nome' => 'Frente', 'qtde_boa' => '10000.0000'],
            ['ordem' => 2, 'nome' => 'Verso', 'qtde_boa' => '0.0000'],
        ];
        $item->setRelation('ordensProducao', new Collection([$op]));

        $out = NfeModelosFiscais::doPedidoItem($item, '10000.0000');

        $this->assertCount(1, $out);
        $this->assertSame('Frente', $out[0]['nome']);
        $this->assertSame('10000.0000', $out[0]['qtde']);
    }

    public function test_sem_op_usa_composicao_equal_split(): void
    {
        $item = new PedidoItem;
        $item->especificacao = [
            'modelos_composicao' => [
                ['nome' => 'Frente'],
                ['nome' => 'Verso'],
            ],
        ];
        $item->setRelation('ordensProducao', new Collection);

        $out = NfeModelosFiscais::doPedidoItem($item, '10000.0000');

        $this->assertCount(2, $out);
        $this->assertSame('5000.0000', $out[0]['qtde']);
        $this->assertSame('5000.0000', $out[1]['qtde']);
    }
}
