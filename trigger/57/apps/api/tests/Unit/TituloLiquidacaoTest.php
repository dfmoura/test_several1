<?php

namespace Tests\Unit;

use App\Models\EstoqueSaldo;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\Titulo;
use App\Models\User;
use App\Models\Venda;
use App\Services\Checkout\CheckoutLinkService;
use App\Services\Cobranca\FakeInterCobrancaClient;
use App\Services\Faturamento\FaturamentoService;
use App\Services\Financeiro\TituloBaixaService;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * BL-042 — PAGA liquida TIT no FAT; DISPENSADA deixa ABERTO; baixa manual.
 */
class TituloLiquidacaoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        FakeInterCobrancaClient::reset();
        config(['literp.checkout.require_pagamento' => true]);
        config(['literp.cobranca.driver' => 'fake']);
        config(['literp.checkout.public_base_url' => 'https://sandliterp.triggerti.com']);
    }

    public function test_paga_fatura_titulo_baixado_pre_recebimento(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);
        $fat = app(FaturamentoService::class);

        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);
        $link = $checkout->emitirCobrancaELink($venda);
        $checkout->simularPagamentoPublico($link['token']);
        $svc->confirmar($venda->fresh(), $user);

        $preview = $fat->preview($venda->fresh());
        $this->assertTrue(
            collect($preview['avisos'])->contains(
                fn (string $a) => str_contains($a, 'líquidados') || str_contains($a, 'liquidados')
            )
        );

        $faturamento = $fat->faturar($venda->fresh(), $user);
        $tit = $faturamento->titulos->first();
        $this->assertSame('BAIXADO', $tit->status);
        $this->assertSame(Titulo::BAIXA_PRE_RECEBIMENTO, $tit->baixa_origem);
    }

    public function test_dispensada_fatura_titulo_aberto_e_baixa_manual(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);
        $fat = app(FaturamentoService::class);
        $baixas = app(TituloBaixaService::class);

        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);
        $checkout->dispensarCobranca($venda);
        $svc->confirmar($venda->fresh(), $user);
        $faturamento = $fat->faturar($venda->fresh(), $user);

        $tit = $faturamento->titulos->first();
        $this->assertSame('ABERTO', $tit->status);

        $baixado = $baixas->baixar($tit, $user, 'lab');
        $this->assertSame('BAIXADO', $baixado->status);
        $this->assertSame(Titulo::BAIXA_MANUAL, $baixado->baixa_origem);

        $idem = $baixas->baixar($baixado, $user);
        $this->assertSame('BAIXADO', $idem->status);
    }

    public function test_estorno_cancela_titulo_pre_pago(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);
        $fat = app(FaturamentoService::class);

        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);
        $link = $checkout->emitirCobrancaELink($venda);
        $checkout->simularPagamentoPublico($link['token']);
        $svc->confirmar($venda->fresh(), $user);
        $faturamento = $fat->faturar($venda->fresh(), $user);
        $this->assertSame('BAIXADO', $faturamento->titulos->first()->status);

        $est = $fat->estornar($faturamento, $user, 'lab');
        $this->assertSame('ESTORNADO', $est->status);
        $this->assertSame('CANCELADO', $est->titulos->first()->status);
        $this->assertSame('CONFIRMADA', $venda->fresh()->status);
    }

    /**
     * @return array{0: User, 1: Parceiro, 2: Produto}
     */
    private function seedBase(): array
    {
        $user = User::factory()->create();
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-TIT',
            'documento' => '39053344705',
            'nome' => 'Cliente Titulo',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'email' => 'tit@lab.local',
            'uf' => 'RJ',
            'cep' => '20040002',
            'logradouro' => 'Av Rio',
            'numero' => '1',
            'bairro' => 'Centro',
            'municipio' => 'Rio de Janeiro',
            'municipio_ibge' => '3304557',
            'ind_ie_dest' => 9,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-TIT',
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
            'qtde' => '5000',
            'custo_medio' => '0.05',
        ]);

        return [$user, $cliente, $produto];
    }
}
