<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\Orcamento;
use App\Models\OrdemProducao;
use App\Models\PaEmbalagem;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoCaixaEnvio;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Estoque\PedidoCaixasPedido;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Producao\PaEmbalagemService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Pedido misto: A separar só pega; caixas do envio nascem no PED pronto.
 * Só-REV continua exigindo caixa na separação.
 */
class PedidoMistoCaixasTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $user;

    private Pedido $pedido;

    private PedidoItem $revenda;

    private Produto $caixa;

    private Produto $rev;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'estoque.ler',
            'estoque.escrever',
            'producao.ler',
            'producao.escrever',
            'faturamento.ler',
            'orcamento.ler',
        ] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-MIX1',
            'razao_social' => 'Misto Caixas',
            'nome_fantasia' => 'Mix',
            'cnpj' => '33444555000181',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-MIX1',
            'razao_social' => 'CLIENTE MISTO',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
        ]);

        $this->rev = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'REV-MIX-01',
            'familia' => 'REV',
            'descricao_fiscal' => 'RIBBON MISTO',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'controla_lote' => false,
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $this->rev->id,
            'qtde' => '20.0000',
            'unidade' => 'UN',
            'custo_medio' => '2.000000',
        ]);

        $this->caixa = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-CX-MIX',
            'familia' => 'EMB',
            'descricao_fiscal' => 'CAIXA PAPELAO 250X200X200',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'atributos' => ['comp_mm' => '250', 'larg_mm' => '200', 'alt_mm' => '200', 'peso_kg' => '0.200'],
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $this->caixa->id,
            'qtde' => '30.0000',
            'unidade' => 'UN',
            'custo_medio' => '1.500000',
        ]);

        $orc = Orcamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => 91,
            'codigo' => 'ORC-2026-00091',
            'versao' => 1,
            'parceiro_id' => $parceiro->id,
            'cliente_nome' => 'CLIENTE MISTO',
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => AdiantamentoService::FIN_LIBERADO,
            'input_snapshot' => [],
            'result_snapshot' => [],
            'tolerancia_qtd_pct' => 0,
        ]);

        $this->pedido = Pedido::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PED-2026-MIX01',
            'orcamento_id' => $orc->id,
            'parceiro_id' => $parceiro->id,
            'status' => Pedido::STATUS_EM_PRODUCAO,
            'tolerancia_qtd_pct' => '0',
            'snapshot' => [],
        ]);

        $etiqueta = PedidoItem::query()->create([
            'empresa_id' => $this->empresa->id,
            'pedido_id' => $this->pedido->id,
            'ordem' => 1,
            'descricao' => 'Etiqueta mista',
            'necessidade' => PedidoItem::NEC_PRODUCAO,
            'familia_fiscal' => 'PA-ETQ',
            'unidade' => 'UN',
            'qtde_pedida' => '2000.0000',
            'qtde_produzida' => '2000.0000',
            'qtde_faturavel' => '2000.0000',
            'status' => PedidoItem::STATUS_PRODUZIDO,
        ]);

        $this->revenda = PedidoItem::query()->create([
            'empresa_id' => $this->empresa->id,
            'pedido_id' => $this->pedido->id,
            'ordem' => 2,
            'descricao' => 'Ribbon',
            'necessidade' => PedidoItem::NEC_REVENDA,
            'familia_fiscal' => 'REV',
            'produto_pa_id' => $this->rev->id,
            'unidade' => 'UN',
            'qtde_pedida' => '4.0000',
            'status' => PedidoItem::STATUS_PENDENTE,
        ]);

        $op = OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-MIX01',
            'pedido_id' => $this->pedido->id,
            'pedido_item_id' => $etiqueta->id,
            'status' => OrdemProducao::STATUS_CONCLUIDA,
            'qtde_planejada' => '2000.0000',
            'qtde_boa' => '2000.0000',
            'qtde_refugo' => '0.0000',
            'concluida_em' => now(),
        ]);

        PaEmbalagem::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMBPA-2026-00091',
            'pedido_id' => $this->pedido->id,
            'pedido_item_id' => $etiqueta->id,
            'ordem_producao_id' => $op->id,
            'status' => PaEmbalagem::STATUS_CONFIRMADA,
            'qtde_etiquetas' => '2000.0000',
            'qtde_bobinas' => 2,
            'qtde_caixas' => 2,
            'caixa_produto_id' => $this->caixa->id,
            'origem' => PaEmbalagem::ORIGEM_MANUAL,
            'confirmada_em' => now(),
        ]);

        $this->user = User::query()->create([
            'codigo' => 'USR-MIX1',
            'name' => 'Chao Mix',
            'email' => 'mix@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->user->givePermissionTo([
            'estoque.ler',
            'estoque.escrever',
            'producao.ler',
            'producao.escrever',
            'faturamento.ler',
            'orcamento.ler',
        ]);
        $this->user->empresas()->attach($this->empresa->id, ['padrao' => true]);
    }

    /** @return array<string, string> */
    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_misto_separa_sem_caixa_e_fecha_caixas_no_pedido(): void
    {
        Sanctum::actingAs($this->user);

        $showSep = $this->withHeaders($this->h())
            ->getJson('/api/v1/estoque/separacoes/'.$this->revenda->id);
        $showSep->assertOk();
        $showSep->assertJsonPath('data.pedido_misto', true);

        $this->withHeaders($this->h())
            ->postJson('/api/v1/estoque/separacoes/'.$this->revenda->id.'/confirmar', [])
            ->assertOk();

        $this->revenda->refresh();
        $this->assertSame(PedidoItem::STATUS_PRODUZIDO, $this->revenda->status);

        $pedido = $this->withHeaders($this->h())->getJson('/api/v1/pedidos/'.$this->pedido->id);
        $pedido->assertOk();
        $pedido->assertJsonPath('data.caixas_pedido.misto', true);
        $pedido->assertJsonPath('data.caixas_pedido.confirmada', false);
        $pedido->assertJsonPath('data.apto_faturar', false);

        $volAntes = app(PaEmbalagemService::class)->volumesTransportePedido(
            $this->empresa,
            $this->pedido->fresh(['itens']),
        );
        $this->assertNull($volAntes['quantidade']);

        $preview = $this->withHeaders($this->h())
            ->getJson('/api/v1/pedidos/'.$this->pedido->id.'/faturamento-preview');
        $preview->assertOk();
        $this->assertFalse($preview->json('data.apto'));
        $this->assertTrue(
            collect($preview->json('data.bloqueios'))->contains(
                fn ($m) => is_string($m) && str_contains($m, 'caixas do pedido')
            )
        );

        $ok = $this->withHeaders($this->h())->postJson('/api/v1/pedidos/'.$this->pedido->id.'/caixas', [
            'caixa_produto_id' => $this->caixa->id,
            'qtde_caixas' => 3,
        ]);
        $ok->assertOk();
        $ok->assertJsonPath('data.caixas_pedido.confirmada', true);
        $ok->assertJsonPath('data.caixas_pedido.qtde_caixas', 3);
        $ok->assertJsonPath('data.apto_faturar', true);
        $previewOk = $this->withHeaders($this->h())
            ->getJson('/api/v1/pedidos/'.$this->pedido->id.'/faturamento-preview');
        $previewOk->assertOk();
        $avisosFiscais = $previewOk->json('data.fiscal.avisos') ?? [];
        $this->assertFalse(
            collect($avisosFiscais)->contains(
                fn ($m) => is_string($m) && str_contains($m, 'sem caixa de estoque')
            )
        );

        $vol = app(PaEmbalagemService::class)->volumesTransportePedido(
            $this->empresa,
            $this->pedido->fresh(['itens']),
        );
        $this->assertSame(3, $vol['quantidade']);

        $linha = app(PedidoCaixasPedido::class)->linha($this->empresa, $this->pedido->fresh(['itens']));
        $this->assertNotNull($linha);
        $this->assertSame(3, $linha['qtde']);

        $ok->assertJsonPath('data.etiquetas_envio.imprimivel', true);
        $pack = $ok->json('data.caixas_envio_packing');
        $this->assertIsArray($pack);

        $lote = $this->withHeaders($this->h())
            ->getJson('/api/v1/pedidos/'.$this->pedido->id.'/embalagem/etiquetas');
        $lote->assertOk();
        $this->assertCount(3, $lote->json('data.caixas'));
        $this->assertSame('ENVIO', $lote->json('data.caixas.0.familia'));
        $this->assertTrue((bool) $lote->json('data.caixas.0.mista'));
        $this->assertNotEmpty($lote->json('data.caixas.0.conteudo_envio'));
        $this->assertNotSame('MISTA', $lote->json('data.caixas.0.hero'));
        $this->assertStringNotContainsString('RIBBON MISTO', (string) $lote->json('data.caixas.0.hero'));
        $this->assertStringNotContainsString(' + ', (string) $lote->json('data.caixas.0.hero'));
        $tipos = collect($lote->json('data.caixas.0.conteudo_envio'))->pluck('tipo')->all();
        $this->assertContains('PA', $tipos);
        $this->assertContains('REVENDA', $tipos);
        $rev = collect($lote->json('data.caixas.0.conteudo_envio'))->firstWhere('tipo', 'REVENDA');
        $this->assertSame('REV-MIX-01', $rev['codigo'] ?? null);
        $this->assertSame('2.0000', $rev['qtde'] ?? null);
        $rev2 = collect($lote->json('data.caixas.1.conteudo_envio'))->firstWhere('tipo', 'REVENDA');
        $rev3 = collect($lote->json('data.caixas.2.conteudo_envio'))->firstWhere('tipo', 'REVENDA');
        $this->assertSame('1.0000', $rev2['qtde'] ?? null);
        $this->assertSame('1.0000', $rev3['qtde'] ?? null);
        $this->assertStringStartsWith('CX:', (string) $lote->json('data.caixas.0.qr_payload'));
        $paBobinas = collect($lote->json('data.caixas'))->sum(
            fn ($cx) => collect($cx['conteudo_envio'] ?? [])
                ->where('tipo', 'PA')
                ->sum(fn ($ln) => (int) ($ln['bobinas'] ?? 0))
        );
        $this->assertSame(2, $paBobinas);
        foreach ($lote->json('data.faces') as $face) {
            if (($face['tipo'] ?? '') === 'CAIXA') {
                $this->assertSame('ENVIO', $face['familia'] ?? null);
            }
        }
        $this->assertSame('CX01-CX03', $vol['numeracao']);

        $chaves = collect($pack['bobinas'])->pluck('chave')->all();
        $this->assertCount(2, $chaves);
        $itemRev = (int) $this->revenda->id;
        $custom = $this->withHeaders($this->h())
            ->postJson('/api/v1/pedidos/'.$this->pedido->id.'/caixas/conteudo', [
                'caixas' => [
                    [
                        'sequencia' => 1,
                        'bobina_chaves' => [$chaves[0]],
                        'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '2.0000']],
                    ],
                    [
                        'sequencia' => 2,
                        'bobina_chaves' => [$chaves[1]],
                        'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '1.0000']],
                    ],
                    [
                        'sequencia' => 3,
                        'bobina_chaves' => [],
                        'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '1.0000']],
                    ],
                ],
            ]);
        $custom->assertOk();
        $lote2 = $this->withHeaders($this->h())
            ->getJson('/api/v1/pedidos/'.$this->pedido->id.'/embalagem/etiquetas');
        $lote2->assertOk();
        $rev1 = collect($lote2->json('data.caixas.0.conteudo_envio'))->firstWhere('tipo', 'REVENDA');
        $this->assertSame('2.0000', $rev1['qtde'] ?? null);
        $this->assertSame(
            '2.0000',
            collect($lote2->json('data.caixas.0.conteudo_envio'))->firstWhere('tipo', 'REVENDA')['qtde'] ?? null,
        );
        $paCaixa3 = collect($lote2->json('data.caixas.2.conteudo_envio'))->where('tipo', 'PA');
        $this->assertTrue($paCaixa3->isEmpty());
    }

    public function test_misto_embalagem_pa_confirma_rolos_sem_sku_de_caixa(): void
    {
        Sanctum::actingAs($this->user);

        $op = OrdemProducao::query()->where('codigo', 'OP-2026-MIX01')->firstOrFail();
        PaEmbalagem::query()->where('ordem_producao_id', $op->id)->delete();

        $res = $this->withHeaders($this->h())->postJson('/api/v1/ordens-producao/'.$op->id.'/embalar', [
            'qtde_bobinas' => 2,
            'caixa_produto_id' => $this->caixa->id,
            'qtde_caixas' => 9,
        ]);
        $res->assertOk();
        $this->assertNull($res->json('data.caixa_produto_id'));
        $this->assertSame(2, $res->json('data.qtde_bobinas'));
        $this->assertGreaterThanOrEqual(1, (int) $res->json('data.qtde_caixas'));
        $this->assertLessThanOrEqual(2, (int) $res->json('data.qtde_caixas'));

        $vol = app(PaEmbalagemService::class)->volumesTransportePedido(
            $this->empresa,
            $this->pedido->fresh(['itens']),
        );
        $this->assertNull($vol['quantidade']);

        $opOut = $this->withHeaders($this->h())->getJson('/api/v1/ordens-producao/'.$op->id);
        $opOut->assertOk();
        $opOut->assertJsonPath('data.pedido_misto', true);

        $preview = $this->withHeaders($this->h())
            ->getJson('/api/v1/pedidos/'.$this->pedido->id.'/faturamento-preview');
        $preview->assertOk();
        $resumo = (string) $preview->json('data.embalagem.resumo');
        $this->assertStringContainsString('etiqueta', $resumo);
        $this->assertStringNotContainsString('caixa', mb_strtolower($resumo));

        $embId = (int) $res->json('data.id');
        $facesOp = $this->withHeaders($this->h())
            ->getJson('/api/v1/pa-embalagens/'.$embId.'/etiquetas');
        $facesOp->assertOk();
        $this->assertNotEmpty($facesOp->json('data.bobinas'));
        $this->assertSame([], $facesOp->json('data.caixas'));
    }

    public function test_so_revenda_ainda_exige_caixa_na_separacao(): void
    {
        Sanctum::actingAs($this->user);

        $this->pedido->itens()->where('necessidade', PedidoItem::NEC_PRODUCAO)->update([
            'status' => PedidoItem::STATUS_CANCELADO,
        ]);

        $this->withHeaders($this->h())
            ->postJson('/api/v1/estoque/separacoes/'.$this->revenda->id.'/confirmar', [])
            ->assertStatus(422);
    }

    public function test_misto_grava_conteudo_no_mesmo_gesto_das_caixas(): void
    {
        Sanctum::actingAs($this->user);

        $this->withHeaders($this->h())
            ->postJson('/api/v1/estoque/separacoes/'.$this->revenda->id.'/confirmar', [])
            ->assertOk();

        $preview = $this->withHeaders($this->h())
            ->getJson('/api/v1/pedidos/'.$this->pedido->id.'/caixas/sugestao?qtde_caixas=3');
        $preview->assertOk();
        $this->assertCount(3, $preview->json('data.caixas'));
        $this->assertTrue((bool) $preview->json('data.misto'));
        $chaves = collect($preview->json('data.bobinas'))->pluck('chave')->all();
        $this->assertCount(2, $chaves);
        $this->assertSame('2.0000', $preview->json('data.caixas.0.revenda.0.qtde'));
        $this->assertSame('1.0000', $preview->json('data.caixas.1.revenda.0.qtde'));
        $this->assertSame('1.0000', $preview->json('data.caixas.2.revenda.0.qtde'));
        $this->assertTrue((bool) $preview->json('data.revenda.0.qtde_inteira'));
        $this->assertSame(0, PedidoCaixaEnvio::query()->where('pedido_id', $this->pedido->id)->count());

        $itemRev = (int) $this->revenda->id;
        $ok = $this->withHeaders($this->h())->postJson('/api/v1/pedidos/'.$this->pedido->id.'/caixas', [
            'caixa_produto_id' => $this->caixa->id,
            'qtde_caixas' => 3,
            'caixas' => [
                [
                    'sequencia' => 1,
                    'bobina_chaves' => [$chaves[0]],
                    'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '2.0000']],
                ],
                [
                    'sequencia' => 2,
                    'bobina_chaves' => [$chaves[1]],
                    'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '1.0000']],
                ],
                [
                    'sequencia' => 3,
                    'bobina_chaves' => [],
                    'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '1.0000']],
                ],
            ],
        ]);
        $ok->assertOk();
        $ok->assertJsonPath('data.etiquetas_envio.imprimivel', true);
        $ok->assertJsonPath('data.caixas_envio_packing.confirmado', true);

        $lote = $this->withHeaders($this->h())
            ->getJson('/api/v1/pedidos/'.$this->pedido->id.'/embalagem/etiquetas');
        $lote->assertOk();
        $rev1 = collect($lote->json('data.caixas.0.conteudo_envio'))->firstWhere('tipo', 'REVENDA');
        $this->assertSame('2.0000', $rev1['qtde'] ?? null);
        $paCaixa3 = collect($lote->json('data.caixas.2.conteudo_envio'))->where('tipo', 'PA');
        $this->assertTrue($paCaixa3->isEmpty());
        $this->assertNotSame('MISTA', $lote->json('data.caixas.0.hero'));
        $this->assertStringNotContainsString('RIBBON MISTO', (string) $lote->json('data.caixas.0.hero'));

        $this->withHeaders($this->h())->postJson('/api/v1/pedidos/'.$this->pedido->id.'/caixas/conteudo', [
            'caixas' => [
                [
                    'sequencia' => 1,
                    'bobina_chaves' => [$chaves[0]],
                    'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '1.3333']],
                ],
                [
                    'sequencia' => 2,
                    'bobina_chaves' => [$chaves[1]],
                    'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '1.3333']],
                ],
                [
                    'sequencia' => 3,
                    'bobina_chaves' => [],
                    'revenda' => [['pedido_item_id' => $itemRev, 'qtde' => '1.3334']],
                ],
            ],
        ])->assertStatus(422);
    }
}
