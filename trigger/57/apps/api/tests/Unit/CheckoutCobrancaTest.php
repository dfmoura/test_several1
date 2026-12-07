<?php

namespace Tests\Unit;

use App\Models\EstoqueSaldo;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Checkout\CheckoutLinkService;
use App\Services\Cobranca\FakeInterCobrancaClient;
use App\Services\Faturamento\FaturamentoService;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * BL-032…037 / ADR-018 — checkout frete + Bolepix + gate confirmar/faturar.
 */
class CheckoutCobrancaTest extends TestCase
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

    public function test_rascunho_terceiros_sem_frete_ok_confirmar_exige(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $this->assertSame('100.00', (string) $venda->total);
        $this->assertSame('NENHUMA', $venda->cobranca_status);

        $this->expectException(ValidationException::class);
        $svc->confirmar($venda, $user);
    }

    public function test_link_frete_escolha_publica_atualiza_total(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $link = $checkout->gerarLinkFrete($venda, [[
            'servico_id' => 1,
            'servico_nome' => 'PAC',
            'transportadora' => 'Correios',
            'preco' => '12.50',
            'prazo_dias' => 4,
            'caixa' => ['altura' => 15, 'largura' => 15, 'comprimento' => 30, 'peso_kg' => 2],
        ]]);

        $this->assertStringContainsString('https://sandliterp.triggerti.com/p/', $link['url']);

        $checkout->escolherFretePublico($link['token'], ['servico_id' => 1]);
        $venda->refresh();
        $this->assertTrue($venda->temFreteTerceiros());
        $this->assertSame('112.50', (string) $venda->total);

        $cob = $checkout->emitirCobrancaELink($venda);
        $checkout->simularPagamentoPublico($cob['token']);
        $svc->confirmar($venda->fresh(), $user);
        $this->assertSame('CONFIRMADA', $venda->fresh()->status);
    }

    public function test_confirmar_exige_pagamento_pago(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        try {
            $svc->confirmar($venda, $user);
            $this->fail('deveria bloquear Confirmar sem PAGA');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('cobranca', $e->errors());
        }
    }

    public function test_dispensar_cobranca_libera_confirmar_e_faturar(): void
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

        $this->assertTrue($checkout->podeDispensarCobranca($venda));
        $checkout->dispensarCobranca($venda);
        $this->assertSame('DISPENSADA', $venda->fresh()->cobranca_status);
        $this->assertFalse($checkout->podeEmitirCobranca($venda->fresh()));

        $svc->confirmar($venda->fresh(), $user);
        $faturamento = $fat->faturar($venda->fresh(), $user);
        $this->assertSame('CONFIRMADO', $faturamento->status);
        $this->assertCount(1, $faturamento->titulos);
        $this->assertSame('ABERTO', $faturamento->titulos->first()->status);
        $this->assertNull($faturamento->titulos->first()->baixa_origem);
    }

    public function test_dispensar_bloqueado_se_pendente(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);
        $checkout->emitirCobrancaELink($venda);

        $this->expectException(ValidationException::class);
        $checkout->dispensarCobranca($venda->fresh());
    }

    public function test_cobranca_no_rascunho_apos_total_fechado(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);

        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $this->assertTrue($checkout->podeEmitirCobranca($venda));
        $link = $checkout->emitirCobrancaELink($venda);
        $this->assertSame('PENDENTE', $venda->fresh()->cobranca_status);
        $this->assertStringContainsString('/p/', $link['url']);
        $this->assertSame('RASCUNHO', $venda->fresh()->status);
    }

    public function test_frete_publico_depois_emitir_cobranca_publico(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_TERCEIROS,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);

        $link = $checkout->gerarLinkFrete($venda, [[
            'servico_id' => 2,
            'servico_nome' => 'SEDEX',
            'transportadora' => 'Correios',
            'preco' => '25.00',
            'prazo_dias' => 2,
            'caixa' => ['altura' => 15, 'largura' => 15, 'comprimento' => 30, 'peso_kg' => 2],
        ]]);
        $checkout->escolherFretePublico($link['token'], ['servico_id' => 2]);
        $pub = $checkout->resolverPublico($link['token']);
        $this->assertTrue($pub['pode_emitir_cobranca']);

        $apos = $checkout->emitirCobrancaPublico($link['token']);
        $this->assertNotNull($apos['cobranca']);
        $this->assertSame('PENDENTE', $apos['cobranca']['status']);
        $this->assertFalse($apos['pode_emitir_cobranca']);

        // Mesmo token de frete: simular pagamento (lab fake).
        $pago = $checkout->simularPagamentoPublico($link['token']);
        $this->assertSame('PAGA', $pago['cobranca']['status']);
    }

    public function test_cobranca_e_pagamento_liberam_faturar(): void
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
        // Pré-cobrança no rascunho (BL-036), depois confirma e fatura.
        $link = $checkout->emitirCobrancaELink($venda);
        $checkout->simularPagamentoPublico($link['token']);
        $svc->confirmar($venda->fresh(), $user);
        $venda->refresh();

        $faturamento = $fat->faturar($venda, $user);
        $this->assertSame('CONFIRMADO', $faturamento->status);
        $this->assertSame('PAGA', $venda->fresh()->cobranca_status);
        $this->assertCount(1, $faturamento->titulos);
        $tit = $faturamento->titulos->first();
        $this->assertSame('BAIXADO', $tit->status);
        $this->assertSame('PRE_RECEBIMENTO', $tit->baixa_origem);
        $this->assertNotNull($tit->baixado_em);
    }

    public function test_webhook_inter_marca_paga(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $checkout = app(CheckoutLinkService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);
        $link = $checkout->emitirCobrancaELink($venda);
        $codigo = (string) $venda->fresh()->cobranca_codigo_solicitacao;

        $out = $checkout->processarWebhookInter([
            'codigoSolicitacao' => $codigo,
            'situacao' => 'RECEBIDO',
        ]);

        $this->assertTrue($out['ok']);
        $this->assertSame('PAGA', $venda->fresh()->cobranca_status);
        $this->assertStringContainsString('/p/', $link['url']);
        $svc->confirmar($venda->fresh(), $user);
        $this->assertSame('CONFIRMADA', $venda->fresh()->status);
    }

    public function test_legado_dispensada_fatura_sem_bolepix(): void
    {
        [$user, $cliente, $produto] = $this->seedBase();
        $svc = app(VendaService::class);
        $fat = app(FaturamentoService::class);
        $venda = $svc->criar([
            'parceiro_id' => $cliente->id,
            'itens' => [[
                'produto_id' => $produto->id,
                'qtde' => '1000',
                'preco_unitario' => '0.10',
            ]],
        ], $user);
        $venda->cobranca_status = CheckoutLinkService::STATUS_DISPENSADA;
        $venda->save();
        $svc->confirmar($venda->fresh(), $user);

        $faturamento = $fat->faturar($venda->fresh(), $user);
        $this->assertSame('CONFIRMADO', $faturamento->status);
        $this->assertSame('ABERTO', $faturamento->titulos->first()->status);
    }

    /**
     * @return array{0: User, 1: Parceiro, 2: Produto}
     */
    private function seedBase(): array
    {
        $user = User::factory()->create();
        // CPF válido (algoritmo) + ficha apta NF-e.
        $cliente = Parceiro::query()->create([
            'codigo' => 'CLI-COB',
            'documento' => '39053344705',
            'nome' => 'Cliente Checkout',
            'papel' => 'CLIENTE',
            'ativo' => true,
            'email' => 'cliente@lab.local',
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
            'codigo' => 'PRD-COB',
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
