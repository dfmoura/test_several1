<?php

namespace Tests\Unit;

use App\Models\FaturamentoItem;
use App\Services\Fiscal\ItensFiscaisNfe;
use PHPUnit\Framework\TestCase;

class ItensFiscaisNfeTest extends TestCase
{
    public function test_pa_absorve_matriz_faca_e_arte(): void
    {
        $out = ItensFiscaisNfe::consolidar([
            [
                'descricao' => 'Etiqueta promocional',
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '100.0000',
                'preco_unitario' => '2.000000',
                'valor' => '200.00',
            ],
            [
                'descricao' => FaturamentoItem::DESC_MATRIZ,
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '1.0000',
                'preco_unitario' => '40.000000',
                'valor' => '40.00',
            ],
            [
                'descricao' => FaturamentoItem::DESC_FACA,
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '1.0000',
                'preco_unitario' => '10.000000',
                'valor' => '10.00',
            ],
            [
                'descricao' => FaturamentoItem::DESC_ARTE_PREFIX.'Logo',
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '1.0000',
                'preco_unitario' => '5.000000',
                'valor' => '5.00',
            ],
        ]);

        $this->assertCount(1, $out);
        $this->assertSame('Etiqueta promocional', $out[0]['descricao']);
        $this->assertSame('255.00', $out[0]['valor']);
        $this->assertTrue(ItensFiscaisNfe::temSetup([
            ['descricao' => FaturamentoItem::DESC_MATRIZ],
        ]));
    }

    public function test_servico_sem_pa_nao_inventa_mercadoria(): void
    {
        $svc = [
            'descricao' => 'Impressão avulsa',
            'familia_fiscal' => 'SVC',
            'qtde' => '1.0000',
            'preco_unitario' => '80.000000',
            'valor' => '80.00',
        ];
        $out = ItensFiscaisNfe::consolidar([
            $svc,
            [
                'descricao' => FaturamentoItem::DESC_MATRIZ,
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '1.0000',
                'preco_unitario' => '20.000000',
                'valor' => '20.00',
            ],
        ]);

        $this->assertCount(1, $out);
        $this->assertSame('Impressão avulsa', $out[0]['descricao']);
        $this->assertSame('80.00', $out[0]['valor']);
    }

    public function test_desconto_documento_rateia_sem_alterar_vprod(): void
    {
        $out = ItensFiscaisNfe::aplicarDescontoDocumento([
            [
                'descricao' => 'PA A',
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '10.0000',
                'valor' => '200.00',
            ],
            [
                'descricao' => 'PA B',
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '5.0000',
                'valor' => '100.00',
            ],
        ], '30.00');

        $this->assertSame('200.00', $out[0]['valor']);
        $this->assertSame('100.00', $out[1]['valor']);
        $this->assertSame('20.00', $out[0]['valor_desconto']);
        $this->assertSame('10.00', $out[1]['valor_desconto']);
    }

    public function test_expandir_por_modelo_divide_qtde_e_valor(): void
    {
        $out = ItensFiscaisNfe::expandirPorModelo([
            [
                'descricao' => '100X50 · Couchê · 4 cor(es) · Verniz',
                'descricao_pedido' => '100X50 · Couchê · 4 cor(es) · Verniz',
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '10000.0000',
                'preco_unitario' => '0.384000',
                'valor' => '3840.00',
                'pedido_item_id' => 1,
                'modelos_fiscais' => [
                    ['ordem' => 1, 'nome' => 'Frente', 'qtde' => '5000.0000'],
                    ['ordem' => 2, 'nome' => 'Verso', 'qtde' => '5000.0000'],
                ],
            ],
        ]);

        $this->assertCount(2, $out);
        $this->assertSame('5000.0000', $out[0]['qtde']);
        $this->assertSame('5000.0000', $out[1]['qtde']);
        $this->assertSame('1920.00', $out[0]['valor']);
        $this->assertSame('1920.00', $out[1]['valor']);
        $this->assertSame(1, $out[0]['modelo_ordem']);
        $this->assertSame(2, $out[1]['modelo_ordem']);
        $this->assertStringStartsWith('Frente', $out[0]['descricao']);
        $this->assertStringStartsWith('Verso', $out[1]['descricao']);
        $soma = bcadd($out[0]['valor'], $out[1]['valor'], 2);
        $this->assertSame('3840.00', $soma);
    }

    public function test_expandir_um_modelo_mantem_linha(): void
    {
        $linha = [
            'descricao' => 'Etiqueta única',
            'familia_fiscal' => 'PA-ETQ',
            'qtde' => '1000.0000',
            'valor' => '100.00',
            'modelos_fiscais' => [
                ['ordem' => 1, 'nome' => 'Único', 'qtde' => '1000.0000'],
            ],
        ];
        $out = ItensFiscaisNfe::expandirPorModelo([$linha]);
        $this->assertCount(1, $out);
        $this->assertSame('1000.0000', $out[0]['qtde']);
        $this->assertArrayNotHasKey('modelo_ordem', $out[0]);
    }

    public function test_expandir_rejeita_soma_divergente(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        ItensFiscaisNfe::expandirPorModelo([
            [
                'descricao' => 'PA',
                'familia_fiscal' => 'PA-ETQ',
                'qtde' => '100.0000',
                'valor' => '50.00',
                'modelos_fiscais' => [
                    ['ordem' => 1, 'nome' => 'A', 'qtde' => '40.0000'],
                    ['ordem' => 2, 'nome' => 'B', 'qtde' => '40.0000'],
                ],
            ],
        ]);
    }
}
