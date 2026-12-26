<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EstoqueEndereco;
use App\Models\EstoqueLote;
use App\Models\EstoqueMovimento;
use App\Models\EstoqueMovimentoItem;
use App\Models\EstoqueSaldo;
use App\Models\Orcamento;
use App\Models\OrdemProducao;
use App\Models\OrdemProducaoMaterial;
use App\Models\Parceiro;
use App\Models\ProdutoGrupo;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Producao\ProducaoColetaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * ADR_PRODUCAO_COLETA_DIRIGIDA — Fase A: preview FEFO + volumes explícitos.
 */
class ProducaoColetaDirigidaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $user;

    private Produto $mp;

    private Produto $emb;

    private OrdemProducao $op;

    private OrdemProducaoMaterial $matPapel;

    private OrdemProducaoMaterial $matCaixa;

    private EstoqueLote $loteVencido;

    private EstoqueLote $loteVigente;

    private EstoqueLote $loteSemValidade;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['producao.ler', 'producao.escrever', 'estoque.ler', 'estoque.escrever'] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-COL1',
            'razao_social' => 'Coleta Dirigida',
            'nome_fantasia' => 'Coleta',
            'cnpj' => '11222333000181',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-COL1',
            'razao_social' => 'CLIENTE COLETA',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
        ]);

        $this->mp = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-PAP-COL',
            'familia' => 'MP',
            'descricao_fiscal' => 'PAPEL COLETA FEFO',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'custo_medio' => '8.000000',
            'controla_lote' => true,
            'controla_validade' => true,
        ]);

        $this->emb = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-CX-COL',
            'familia' => 'EMB',
            'descricao_fiscal' => 'CAIXA 500x300x300',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'custo_medio' => '1.000000',
            'controla_lote' => false,
        ]);

        $endA = $this->endereco('P01-C02-L01', 1, 2, 1);
        $endB = $this->endereco('P03-C01-L02', 3, 1, 2);
        $endC = $this->endereco('P01-C01-L01', 1, 1, 1);

        $this->loteVencido = $this->lote('LOT-VENC', '100.0000', '2025-01-10', '2025-06-01', $endA, '210', '476.1905');
        $this->loteVigente = $this->lote('LOT-VIG', '120.0000', '2026-03-01', '2027-06-01', $endB, '250', '480.0000');
        $this->loteSemValidade = $this->lote('LOT-SEM', '80.0000', '2026-01-01', null, $endC, '210', '381.0000');

        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $this->mp->id,
            'qtde' => '300.0000',
            'unidade' => 'M2',
            'custo_medio' => '8.000000',
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $this->emb->id,
            'qtde' => '50.0000',
            'unidade' => 'UN',
            'custo_medio' => '1.000000',
        ]);

        $orc = Orcamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => 88,
            'codigo' => 'ORC-2026-00088',
            'versao' => 1,
            'parceiro_id' => $parceiro->id,
            'cliente_nome' => 'CLIENTE COLETA',
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => AdiantamentoService::FIN_LIBERADO,
            'input_snapshot' => [],
            'result_snapshot' => [],
            'tolerancia_qtd_pct' => 20,
        ]);

        $pedido = Pedido::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PED-2026-COL01',
            'orcamento_id' => $orc->id,
            'parceiro_id' => $parceiro->id,
            'status' => Pedido::STATUS_EM_PRODUCAO,
            'tolerancia_qtd_pct' => '20',
        ]);

        $item = PedidoItem::query()->create([
            'empresa_id' => $this->empresa->id,
            'pedido_id' => $pedido->id,
            'ordem' => 1,
            'descricao' => 'Etiqueta coleta',
            'necessidade' => PedidoItem::NEC_PRODUCAO,
            'familia_fiscal' => 'PA-ETQ',
            'unidade' => 'UN',
            'qtde_pedida' => '1000.0000',
            'status' => PedidoItem::STATUS_EM_PRODUCAO,
        ]);

        $this->op = OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-COL01',
            'pedido_id' => $pedido->id,
            'pedido_item_id' => $item->id,
            'status' => OrdemProducao::STATUS_ABERTA,
            'qtde_planejada' => '1000.0000',
        ]);

        $this->matPapel = OrdemProducaoMaterial::query()->create([
            'empresa_id' => $this->empresa->id,
            'ordem_producao_id' => $this->op->id,
            'produto_id' => $this->mp->id,
            'qtde_planejada' => '150.0000',
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'M2',
            'componente' => 'PAPEL',
            'ordem' => 1,
        ]);

        $this->matCaixa = OrdemProducaoMaterial::query()->create([
            'empresa_id' => $this->empresa->id,
            'ordem_producao_id' => $this->op->id,
            'produto_id' => $this->emb->id,
            'qtde_planejada' => '4.0000',
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'UN',
            'componente' => 'MANUAL',
            'origem_texto' => 'extra unidade',
            'ordem' => 2,
        ]);

        $this->user = User::query()->create([
            'codigo' => 'USR-COL1',
            'name' => 'Op Coleta',
            'email' => 'coleta@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->user->givePermissionTo(['producao.ler', 'producao.escrever', 'estoque.ler', 'estoque.escrever']);
        $this->user->empresas()->attach($this->empresa->id, ['padrao' => true]);
    }

    /** @return array<string, string> */
    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    private function endereco(string $codigo, int $p, int $c, int $v): EstoqueEndereco
    {
        return EstoqueEndereco::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => $codigo,
            'prateleira' => $p,
            'coluna' => $c,
            'vao' => $v,
            'largura_m' => EstoqueEndereco::LARGURA_M,
            'profundidade_m' => EstoqueEndereco::PROFUNDIDADE_M,
            'altura_m' => EstoqueEndereco::ALTURA_M,
            'ativo' => true,
        ]);
    }

    private function lote(
        string $codigo,
        string $qtde,
        string $entrada,
        ?string $validade,
        EstoqueEndereco $end,
        string $largura,
        string $comprimento,
    ): EstoqueLote {
        return EstoqueLote::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $this->mp->id,
            'codigo' => $codigo,
            'qtde' => $qtde,
            'unidade' => 'M2',
            'data_entrada' => $entrada,
            'data_validade' => $validade,
            'origem_tipo' => EstoqueLote::ORIGEM_VIRADA,
            'largura_mm' => $largura,
            'comprimento_m' => $comprimento,
            'endereco_id' => $end->id,
        ]);
    }

    /**
     * Locais por filho do plano (refile/sobra) — obrigatórios no devolver com partida/Passa.
     *
     * @param  array<string, mixed>  $plano
     * @return list<array{lote_pai_id: int, tipo: string, endereco_id: int}>
     */
    private function locaisDoPlano(array $plano, int $enderecoId): array
    {
        $pai = (int) ($plano['lote_pai_id'] ?? 0);
        $out = [];
        foreach (['refile', 'sobra'] as $tipo) {
            $geo = is_array($plano[$tipo] ?? null) ? $plano[$tipo] : null;
            if ($geo === null || (float) ($geo['qtde'] ?? 0) <= 0) {
                continue;
            }
            $out[] = [
                'lote_pai_id' => $pai,
                'tipo' => $tipo,
                'endereco_id' => $enderecoId,
            ];
        }

        return $out;
    }

    public function test_show_expoe_preview_fefo_com_local_e_validade(): void
    {
        Sanctum::actingAs($this->user);

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();

        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertTrue($papel['produto']['controla_lote']);
        $this->assertSame('FEFO_FIFO', $papel['retirada']['politica']);
        $this->assertTrue($papel['retirada']['suficiente']);
        $this->assertSame('150.0000', $papel['retirada']['qtde']);

        $ids = collect($papel['retirada']['volumes'])->pluck('lote_id')->all();
        $this->assertSame([$this->loteVencido->id, $this->loteVigente->id], $ids);
        $this->assertSame('100.0000', $papel['retirada']['volumes'][0]['qtde_retirar']);
        $this->assertSame('120.0000', $papel['retirada']['volumes'][1]['qtde_retirar']);
        $this->assertSame('VENCIDO', $papel['retirada']['volumes'][0]['status']);
        $this->assertSame('P01-C02-L01', $papel['retirada']['volumes'][0]['endereco']['codigo']);
        $this->assertEqualsWithDelta(210.0, (float) $papel['retirada']['volumes'][0]['largura_mm'], 0.01);

        $candidatoIds = collect($papel['retirada']['candidatos'])->pluck('lote_id')->all();
        $this->assertContains($this->loteSemValidade->id, $candidatoIds);

        $extra = collect($show->json('data.materiais'))->firstWhere('componente', 'MANUAL');
        $this->assertNotNull($extra);
        $this->assertFalse($extra['retirada']['controla_lote']);
        $this->assertSame([], $extra['retirada']['volumes']);
        $this->assertNull(collect($show->json('data.materiais'))->firstWhere('componente', 'CAIXA'));
    }

    public function test_caixa_fora_do_kit_oculta_e_bloqueia_baixa(): void
    {
        Sanctum::actingAs($this->user);

        $skuCx = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-CX-KIT',
            'familia' => 'EMB',
            'descricao_fiscal' => 'CAIXA LEGADO KIT',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'controla_lote' => false,
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $skuCx->id,
            'qtde' => '10.0000',
            'unidade' => 'UN',
            'custo_medio' => '1.000000',
        ]);

        $matCx = OrdemProducaoMaterial::query()->create([
            'empresa_id' => $this->empresa->id,
            'ordem_producao_id' => $this->op->id,
            'produto_id' => $skuCx->id,
            'qtde_planejada' => '2.0000',
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'UN',
            'componente' => 'CAIXA',
            'origem_texto' => '500x300x300',
            'ordem' => 9,
        ]);

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();
        $this->assertNull(collect($show->json('data.materiais'))->firstWhere('id', $matCx->id));
        $this->assertNull(collect($show->json('data.materiais'))->firstWhere('componente', 'CAIXA'));

        $fail = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            ['material_id' => $matCx->id, 'qtde' => '2']
        );
        $fail->assertStatus(422);
        $this->assertStringContainsString(
            'embalagem',
            mb_strtolower((string) $fail->json('message').json_encode($fail->json('errors')))
        );
        $this->assertSame(0, bccomp((string) $matCx->fresh()->qtde_requisitada, '0', 4));
    }

    public function test_estoque_confirmar_pendentes_baixa_tudo_com_fefo(): void
    {
        Sanctum::actingAs($this->user);

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar-pendentes"
        );
        $ok->assertOk();

        $papel = collect($ok->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $caixa = collect($ok->json('data.materiais'))->firstWhere('id', $this->matCaixa->id);
        $this->assertFalse($papel['pendente']);
        $this->assertFalse($caixa['pendente']);
        $this->assertSame('220.0000', (string) $papel['qtde_requisitada']);
        $this->assertSame('0.0000', (string) $this->loteVencido->fresh()->qtde);
        $this->assertSame('0.0000', (string) $this->loteVigente->fresh()->qtde);
        $this->assertTrue(
            EstoqueMovimento::query()
                ->where('ordem_producao_id', $this->op->id)
                ->where('tipo', EstoqueMovimento::TIPO_SAIDA_PRODUCAO)
                ->exists()
        );

        $again = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar-pendentes"
        );
        $again->assertStatus(422);
    }

    public function test_desfazer_saida_volta_kit_a_falta_pegar(): void
    {
        Sanctum::actingAs($this->user);

        $saldoMpInicial = (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde');
        $saldoEmbInicial = (string) EstoqueSaldo::query()->where('produto_id', $this->emb->id)->value('qtde');

        $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar-pendentes"
        )->assertOk();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();
        $this->assertTrue($show->json('data.pode_desfazer_saida'));

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/desfazer-saida",
            ['motivo' => 'Volume errado na retirada']
        );
        $ok->assertOk();
        $this->assertFalse($ok->json('data.pode_desfazer_saida'));

        $papel = collect($ok->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $extra = collect($ok->json('data.materiais'))->firstWhere('id', $this->matCaixa->id);
        $this->assertTrue($papel['pendente']);
        $this->assertTrue($extra['pendente']);
        $this->assertSame('0.0000', (string) $papel['qtde_requisitada']);
        $this->assertSame('0.0000', (string) $extra['qtde_requisitada']);
        $this->assertSame(
            0,
            bccomp(
                (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde'),
                $saldoMpInicial,
                4
            )
        );
        $this->assertSame(
            0,
            bccomp(
                (string) EstoqueSaldo::query()->where('produto_id', $this->emb->id)->value('qtde'),
                $saldoEmbInicial,
                4
            )
        );
        $this->assertTrue(
            EstoqueMovimento::query()
                ->where('ordem_producao_id', $this->op->id)
                ->where('tipo', EstoqueMovimento::TIPO_ENTRADA_SOBRA)
                ->exists()
        );
    }

    public function test_desfazer_saida_com_passa_restaura_volume_pai_inteiro(): void
    {
        Sanctum::actingAs($this->user);

        // Passa (mesma medida): saída gera partida_prevista pendente — desfazer ≠ «Devolver Passa».
        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $qtdePaiAntes = (string) $this->loteVencido->qtde;
        $localPai = (int) $this->loteVencido->endereco_id;
        $saldoAntes = (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde');

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        )->assertOk();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertSame('pendente', $papel['partida_prevista'][0]['status'] ?? null);
        $this->assertTrue($show->json('data.pode_desfazer_saida'));

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/desfazer-saida",
            ['motivo' => 'Saiu bobina errada — desfazer Passa']
        );
        $ok->assertOk();
        $this->assertFalse($ok->json('data.pode_desfazer_saida'));

        $papelOk = collect($ok->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertTrue($papelOk['pendente']);
        $this->assertSame('0.0000', (string) $papelOk['qtde_requisitada']);
        $pendentes = collect($papelOk['partida_prevista'] ?? [])
            ->where('status', 'pendente')
            ->all();
        $this->assertSame([], $pendentes);

        $pai = $this->loteVencido->fresh();
        $this->assertSame(0, bccomp((string) $pai->qtde, $qtdePaiAntes, 4));
        $this->assertSame($localPai, (int) $pai->endereco_id);
        $this->assertSame(
            0,
            bccomp(
                (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde'),
                $saldoAntes,
                4
            )
        );
    }

    public function test_desfazer_saida_apos_devolver_passa_restaura_como_se_nada(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $qtdePaiAntes = (string) $this->loteVencido->qtde;
        $saldoAntes = (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde');

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        )->assertOk();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $aDev = collect($papel['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVencido->id);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);
        $localPai = (int) $this->loteVencido->endereco_id;

        // Devolve só a Passa (filho novo) — estado que antes quebrava o desfazer.
        $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Passa — guardar sobra',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => $qtdeDev],
                ],
            ]
        )->assertOk();

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/desfazer-saida",
            ['motivo' => 'Desfazer tudo — como se não tivesse saído']
        );
        $ok->assertOk();
        $this->assertFalse($ok->json('data.pode_desfazer_saida'));

        $papelOk = collect($ok->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertSame('0.0000', (string) $papelOk['qtde_requisitada']);
        $this->assertSame([], $papelOk['partida_prevista'] ?? []);

        $pai = $this->loteVencido->fresh();
        $this->assertSame(0, bccomp((string) $pai->qtde, $qtdePaiAntes, 4));
        $this->assertSame($localPai, (int) $pai->endereco_id);
        $this->assertSame(
            0,
            bccomp(
                (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde'),
                $saldoAntes,
                4
            )
        );

        // Segunda chamada: sem saída residual — não acumula.
        $again = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/desfazer-saida",
            ['motivo' => 'Não deve acumular']
        );
        $again->assertStatus(422);
        $this->assertSame(
            0,
            bccomp(
                (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde'),
                $saldoAntes,
                4
            )
        );
        $this->assertSame(0, bccomp((string) $this->loteVencido->fresh()->qtde, $qtdePaiAntes, 4));
    }

    public function test_volumes_baixados_liquidos_apos_desfazer_e_nova_saida(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        )->assertOk();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $aDev = collect($papel['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVencido->id);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);

        $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Passa — guardar sobra',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => $qtdeDev],
                ],
            ]
        )->assertOk();

        $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/desfazer-saida",
            ['motivo' => 'Refazer escolha']
        )->assertOk();

        // Pai de volta na prateleira para a nova saída.
        $this->loteVencido->refresh();
        $this->assertGreaterThan(0, (float) $this->loteVencido->qtde);

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => (string) $this->loteVencido->qtde],
                ],
            ]
        )->assertOk();

        $show2 = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papel2 = collect($show2->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $baixados = collect($papel2['retirada']['volumes_baixados'] ?? []);
        // Uma linha líquida do volume pai — sem PRT fantasma nem VIR duplicado.
        $this->assertCount(1, $baixados);
        $this->assertSame($this->loteVencido->id, (int) $baixados->first()['lote_id']);
        $codigos = $baixados->pluck('codigo')->filter()->all();
        foreach ($codigos as $cod) {
            $this->assertStringNotContainsString('PRT-', (string) $cod);
        }
    }

    public function test_saida_bloqueada_enquanto_acabamento_sem_sku(): void
    {
        Sanctum::actingAs($this->user);

        $grupo = ProdutoGrupo::query()->create([
            'codigo' => 'MP-FLM',
            'nome' => 'Filmes',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
        $filme = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-FLM-GATE',
            'familia' => 'MP',
            'grupo_id' => $grupo->id,
            'descricao_fiscal' => 'BOPP GATE',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'controla_lote' => true,
            'custo_medio' => '4.000000',
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $filme->id,
            'qtde' => '80.0000',
            'unidade' => 'M2',
            'custo_medio' => '4.000000',
        ]);
        $end = $this->endereco('P09-C01-L01', 9, 1, 1);
        EstoqueLote::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $filme->id,
            'codigo' => 'LOT-GATE-FLM',
            'qtde' => '80.0000',
            'unidade' => 'M2',
            'data_entrada' => '2026-01-01',
            'data_validade' => '2027-06-01',
            'origem_tipo' => EstoqueLote::ORIGEM_VIRADA,
            'largura_mm' => '250',
            'comprimento_m' => '320',
            'endereco_id' => $end->id,
        ]);

        $acab = OrdemProducaoMaterial::query()->create([
            'empresa_id' => $this->empresa->id,
            'ordem_producao_id' => $this->op->id,
            'produto_id' => null,
            'grupo_id' => $grupo->id,
            'qtde_planejada' => '12.0000',
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'M2',
            'componente' => 'ACABAMENTO',
            'origem_texto' => 'LAMINAÇÃO',
            'ordem' => 3,
        ]);

        $caixaAntes = (string) EstoqueSaldo::query()->where('produto_id', $this->emb->id)->value('qtde');

        $parcial = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            ['linhas' => [['material_id' => $this->matCaixa->id]]],
        );
        $parcial->assertStatus(422);
        $parcial->assertJsonFragment([
            'materiais' => ['Escolha o acabamento antes de confirmar a saída.'],
        ]);
        $this->assertSame(
            $caixaAntes,
            (string) EstoqueSaldo::query()->where('produto_id', $this->emb->id)->value('qtde'),
        );

        $lote = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar-pendentes"
        );
        $lote->assertStatus(422);
        $lote->assertJsonFragment([
            'materiais' => ['Escolha o acabamento antes de confirmar a saída.'],
        ]);

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/escolha",
            ['material_id' => $acab->id, 'produto_id' => $filme->id],
        )->assertOk();

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar-pendentes"
        );
        $ok->assertOk();
        $this->assertFalse(
            collect($ok->json('data.materiais'))->firstWhere('id', $this->matCaixa->id)['pendente']
        );
        $this->assertFalse(
            collect($ok->json('data.materiais'))->firstWhere('id', $acab->id)['pendente']
        );
    }

    public function test_requisitar_com_volumes_da_sugestao_debita_exato(): void
    {
        Sanctum::actingAs($this->user);

        $req = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '150.0000',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                    ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                ],
            ]
        );
        $req->assertOk();

        $this->assertSame('0.0000', (string) $this->loteVencido->fresh()->qtde);
        $this->assertSame('0.0000', (string) $this->loteVigente->fresh()->qtde);
        $this->assertSame('80.0000', (string) $this->loteSemValidade->fresh()->qtde);
        $this->assertSame('80.0000', (string) EstoqueSaldo::query()
            ->where('produto_id', $this->mp->id)
            ->value('qtde'));

        $papel = collect($req->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $this->assertFalse($papel['pendente']);
        $baixados = collect($papel['retirada']['volumes_baixados'])->pluck('lote_id')->all();
        $this->assertSame([$this->loteVencido->id, $this->loteVigente->id], $baixados);
    }

    public function test_devolver_volume_antes_de_concluir_restaura_lote_e_pendente(): void
    {
        Sanctum::actingAs($this->user);

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '150.0000',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                    ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                ],
            ]
        )->assertOk();

        $semVolume = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '50.0000',
                'motivo' => 'Bobina errada',
            ]
        );
        $semVolume->assertStatus(422);

        $dev = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Bobina errada na mesa',
                'volumes' => [
                    ['lote_id' => $this->loteVigente->id, 'qtde' => '50.0000'],
                ],
            ]
        );
        $dev->assertOk();

        $this->assertSame('0.0000', (string) $this->loteVencido->fresh()->qtde);
        $this->assertSame('50.0000', (string) $this->loteVigente->fresh()->qtde);
        $papel = collect($dev->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $this->assertFalse($papel['pendente']);
        $this->assertSame('170.0000', (string) $papel['qtde_requisitada']);
        $aDevolver = collect($papel['retirada']['volumes_a_devolver'])->pluck('lote_id')->all();
        $this->assertEqualsCanonicalizing(
            [$this->loteVencido->id, $this->loteVigente->id],
            $aDevolver
        );

        $devResto = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Não usa mais',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                    ['lote_id' => $this->loteVigente->id, 'qtde' => '70.0000'],
                ],
            ]
        );
        $devResto->assertOk();
        $papelFinal = collect($devResto->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $this->assertTrue($papelFinal['pendente']);
        $this->assertSame('0.0000', (string) $papelFinal['qtde_requisitada']);
        $this->assertSame('100.0000', (string) $this->loteVencido->fresh()->qtde);
        $this->assertSame('300.0000', (string) EstoqueSaldo::query()
            ->where('produto_id', $this->mp->id)
            ->value('qtde'));
    }

    public function test_override_sem_motivo_grava_outro_volume(): void
    {
        Sanctum::actingAs($this->user);

        // Necessidade = qtde_planejada (não a qtde do cliente). Um volume de 80 m² cobre 80 m².
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '80.0000',
                'volumes' => [
                    ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                ],
            ]
        );
        $ok->assertOk();
        $this->assertSame('0.0000', (string) $this->loteSemValidade->fresh()->qtde);
        $this->assertSame('100.0000', (string) $this->loteVencido->fresh()->qtde);

        $mov = EstoqueMovimento::query()
            ->where('ordem_producao_id', $this->op->id)
            ->where('tipo', EstoqueMovimento::TIPO_SAIDA_PRODUCAO)
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('Saída para ', (string) $mov->observacao);
        $this->assertStringNotContainsString('Volume fora da sugestão FEFO', (string) $mov->observacao);
        $this->assertTrue(
            EstoqueMovimentoItem::query()
                ->where('movimento_id', $mov->id)
                ->where('lote_id', $this->loteSemValidade->id)
                ->exists()
        );
    }

    public function test_override_com_motivo_opcional_grava_observacao(): void
    {
        Sanctum::actingAs($this->user);

        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '80.0000',
                'volumes' => [
                    ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                ],
                'volumes_motivo' => 'Rolo já na máquina',
            ]
        );
        $ok->assertOk();

        $mov = EstoqueMovimento::query()
            ->where('ordem_producao_id', $this->op->id)
            ->where('tipo', EstoqueMovimento::TIPO_SAIDA_PRODUCAO)
            ->first();
        $this->assertNotNull($mov);
        $this->assertStringContainsString('Rolo já na máquina', (string) $mov->observacao);
    }

    public function test_requisitar_sem_volumes_continua_fefo_compativel(): void
    {
        Sanctum::actingAs($this->user);

        $req = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            ['material_id' => $this->matPapel->id]
        );
        $req->assertOk();

        $this->assertSame('0.0000', (string) $this->loteVencido->fresh()->qtde);
        $this->assertSame('0.0000', (string) $this->loteVigente->fresh()->qtde);
        $this->assertSame('80.0000', (string) $this->loteSemValidade->fresh()->qtde);
    }

    public function test_preview_endpoint_respeita_qtde_informada(): void
    {
        Sanctum::actingAs($this->user);

        $res = $this->withHeaders($this->h())->getJson(
            "/api/v1/ordens-producao/{$this->op->id}/retirada?material_id={$this->matPapel->id}&qtde=80"
        );
        $res->assertOk();
        $this->assertSame('80.0000', $res->json('data.qtde'));
        $this->assertCount(1, $res->json('data.volumes'));
        $this->assertSame($this->loteVencido->id, (int) $res->json('data.volumes.0.lote_id'));
        $this->assertSame('100.0000', $res->json('data.volumes.0.qtde_retirar'));
    }

    public function test_unidade_sem_lote_rejeita_quantidade_fracionada_e_aceita_inteira(): void
    {
        Sanctum::actingAs($this->user);

        $fail = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            ['material_id' => $this->matCaixa->id, 'qtde' => '3.3333']
        );
        $fail->assertStatus(422);
        $this->assertStringContainsString('inteira', (string) $fail->json('message').json_encode($fail->json('errors')));
        $this->assertSame(0, bccomp((string) $this->matCaixa->fresh()->qtde_requisitada, '0', 4));
        $this->assertSame('50.0000', (string) EstoqueSaldo::query()->where('produto_id', $this->emb->id)->value('qtde'));

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            ['material_id' => $this->matCaixa->id, 'qtde' => '4']
        );
        $ok->assertOk();
        $this->assertSame('4.0000', (string) $this->matCaixa->fresh()->qtde_requisitada);
        $this->assertSame('46.0000', (string) EstoqueSaldo::query()->where('produto_id', $this->emb->id)->value('qtde'));
    }

    public function test_sku_sem_lote_rejeita_volumes(): void
    {
        Sanctum::actingAs($this->user);

        $fail = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matCaixa->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '4.0000'],
                ],
            ]
        );
        $fail->assertStatus(422);
    }

    public function test_fila_estoque_confirmar_qr_e_handoff(): void
    {
        Sanctum::actingAs($this->user);

        $fila = $this->withHeaders($this->h())->getJson('/api/v1/estoque/retiradas');
        $fila->assertOk();
        $this->assertSame(1, (int) $fila->json('data.resumo.a_retirar'));
        $this->assertSame(0, (int) $fila->json('data.resumo.a_entregar'));
        $this->assertSame($this->op->id, (int) $fila->json('data.a_retirar.0.id'));

        $this->loteVencido->ensureQrToken();
        $qr = $this->withHeaders($this->h())->getJson(
            '/api/v1/estoque/retiradas/'.$this->op->id.'/volume?payload='.urlencode($this->loteVencido->qrPayload())
        );
        $qr->assertOk();
        $this->assertSame($this->loteVencido->id, (int) $qr->json('data.lote_id'));

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '150.0000',
                        'volumes' => [
                            ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                            ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                        ],
                    ],
                    ['material_id' => $this->matCaixa->id],
                ],
            ]
        );
        $ok->assertOk();
        $this->assertFalse(
            collect($ok->json('data.materiais'))->firstWhere('id', $this->matPapel->id)['pendente']
        );
        $this->assertTrue($ok->json('data.pode_entregar_insumos'));
        $this->assertFalse($ok->json('data.handoff.entregue'));

        $fila2 = $this->withHeaders($this->h())->getJson('/api/v1/estoque/retiradas');
        $this->assertSame(0, (int) $fila2->json('data.resumo.a_retirar'));
        $this->assertSame(1, (int) $fila2->json('data.resumo.a_entregar'));

        $painel = $this->withHeaders($this->h())->getJson('/api/v1/painel');
        $painel->assertOk();
        $ids = collect($painel->json('data.filas'))->pluck('id');
        $this->assertFalse($ids->contains('op_separacao'));
        $this->assertTrue($ids->contains('op_curso'));

        $ent = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/entregar-insumos",
            ['recebido_por' => 'João da máquina']
        );
        $ent->assertOk();
        $this->assertTrue($ent->json('data.handoff.entregue'));
        $this->assertSame('João da máquina', $ent->json('data.handoff.recebidos_nome'));
        $this->assertFalse($ent->json('data.pode_entregar_insumos'));

        $fila3 = $this->withHeaders($this->h())->getJson('/api/v1/estoque/retiradas');
        $this->assertSame(0, (int) $fila3->json('data.resumo.total'));

        $comp = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '80.0000',
                'complementar' => true,
                'volumes' => [
                    ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                ],
            ]
        );
        $comp->assertOk();
        $this->assertFalse($comp->json('data.handoff.entregue'));
        $this->assertTrue($comp->json('data.pode_entregar_insumos'));
    }

    public function test_ficha_confronta_ciclo_avaria_e_reposicao_no_chao(): void
    {
        Sanctum::actingAs($this->user);

        $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '150.0000',
                        'volumes' => [
                            ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                            ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                        ],
                    ],
                    ['material_id' => $this->matCaixa->id],
                ],
            ]
        )->assertOk();

        $ficha = $this->withHeaders($this->h())->getJson('/api/v1/estoque/retiradas/'.$this->op->id);
        $ficha->assertOk();
        $this->assertCount(2, $ficha->json('data.ficha_retirada.linhas'));
        $this->assertCount(2, $ficha->json('data.ficha_retirada.ciclos'));
        $papel = collect($ficha->json('data.ficha_retirada.linhas'))->firstWhere('material_id', $this->matPapel->id);
        $this->assertSame('220.0000', $papel['requisitado']);
        $this->assertFalse($papel['pendente']);
        $this->assertSame('MOV-', substr((string) $ficha->json('data.ficha_retirada.ciclos.0.movimento_codigo'), 0, 4));

        $av = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/avaria",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '20.0000',
                'motivo' => 'Rolo rasgado na mesa',
            ]
        );
        $av->assertOk();
        $papelAv = collect($av->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $this->assertSame('20.0000', $papelAv['qtde_avaria']);
        // SKU com lote: avaria por qtde também amarra avaria_lotes (ficha/devolver).
        $this->assertNotEmpty($papelAv['avaria_lotes']);
        $this->assertSame(20.0, (float) collect($papelAv['avaria_lotes'])->sum(fn ($r) => (float) $r['qtde']));

        $prev = $this->withHeaders($this->h())->getJson(
            '/api/v1/estoque/retiradas/'.$this->op->id.'/preview?material_id='.$this->matPapel->id.'&qtde=20'
        );
        $prev->assertOk();
        $this->assertTrue($prev->json('data.controla_lote'));

        $repo = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '80.0000',
                        'complementar' => true,
                        'volumes' => [
                            ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                        ],
                    ],
                ],
            ]
        );
        $repo->assertOk();
        $this->assertCount(3, $repo->json('data.ficha_retirada.ciclos'));
        $this->assertTrue($repo->json('data.ficha_retirada.ciclos.2.complementar'));
        $this->assertSame(
            '300.0000',
            collect($repo->json('data.ficha_retirada.linhas'))->firstWhere('material_id', $this->matPapel->id)['requisitado']
        );
    }

    public function test_avaria_por_volume_na_op_exclui_devolver_e_permite_substituto(): void
    {
        Sanctum::actingAs($this->user);

        // 1ª saída cobre a planejada (150) com bobinas inteiras — soma do cliente não redefine.
        $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '220.0000',
                        'volumes' => [
                            ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                            ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                        ],
                    ],
                ],
            ]
        )->assertOk();

        $av = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/avaria",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Bobina rasgada na mesa',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        );
        $av->assertOk();
        $papel = collect($av->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $this->assertSame('100.0000', $papel['qtde_avaria']);
        $this->assertSame($this->loteVencido->id, (int) $papel['avaria_lotes'][0]['lote_id']);
        $baixado = collect($papel['retirada']['volumes_baixados'])->firstWhere('lote_id', $this->loteVencido->id);
        $this->assertTrue($baixado['avariado']);
        $this->assertSame([$this->loteVigente->id], collect($papel['retirada']['volumes_a_devolver'])->pluck('lote_id')->all());

        $repo = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '80.0000',
                        'complementar' => true,
                        'volumes' => [
                            ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                        ],
                        'volumes_motivo' => 'Substituição após perda do volume',
                    ],
                ],
            ]
        );
        $repo->assertOk();
        $papel2 = collect($repo->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $this->assertSame('300.0000', $papel2['qtde_requisitada']);
        $this->assertSame('100.0000', $papel2['qtde_avaria']);
        $aDevolver = collect($papel2['retirada']['volumes_a_devolver'])->pluck('lote_id')->all();
        $this->assertContains($this->loteSemValidade->id, $aDevolver);
        $this->assertNotContains($this->loteVencido->id, $aDevolver);
    }

    public function test_chao_confirma_extra_por_produto_id(): void
    {
        Sanctum::actingAs($this->user);

        $extra = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-CX-EXTRA',
            'familia' => 'EMB',
            'descricao_fiscal' => 'Caixa extra',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'custo_medio' => '2.000000',
            'controla_lote' => false,
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $extra->id,
            'qtde' => '12.0000',
            'unidade' => 'UN',
            'custo_medio' => '2.000000',
        ]);

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    ['produto_id' => $extra->id, 'qtde' => '2.0000'],
                ],
            ]
        );
        $ok->assertOk();
        $linha = collect($ok->json('data.materiais'))->firstWhere('produto.codigo', 'EMB-CX-EXTRA');
        $this->assertNotNull($linha);
        $this->assertFalse($linha['pendente']);
        $this->assertSame('2.0000', $linha['qtde_requisitada']);
    }

    public function test_entregar_sem_saida_recusado(): void
    {
        Sanctum::actingAs($this->user);

        $this->withHeaders($this->h())
            ->postJson("/api/v1/ordens-producao/{$this->op->id}/entregar-insumos", [
                'recebido_por' => 'Ninguém',
            ])
            ->assertStatus(422);
    }

    public function test_producao_nao_baixa_prateleira(): void
    {
        $chao = User::query()->create([
            'codigo' => 'USR-COL-CHAO',
            'name' => 'Chao Maquina',
            'email' => 'chao.coleta@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $chao->givePermissionTo(['producao.ler', 'producao.escrever']);
        $chao->empresas()->attach($this->empresa->id, ['padrao' => true]);
        Sanctum::actingAs($chao);

        $this->withHeaders($this->h())->getJson('/api/v1/estoque/retiradas')->assertForbidden();
        $this->withHeaders($this->h())
            ->postJson("/api/v1/estoque/retiradas/{$this->op->id}/confirmar", [
                'linhas' => [['material_id' => $this->matCaixa->id]],
            ])
            ->assertForbidden();
    }

    public function test_acabamento_lista_so_o_grupo_e_exige_motivo_fora_dele(): void
    {
        $papelGrupo = ProdutoGrupo::query()->create([
            'codigo' => 'MP-PAP',
            'nome' => 'Papel',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
        $filmeGrupo = ProdutoGrupo::query()->create([
            'codigo' => 'MP-FLM',
            'nome' => 'Filmes',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
        $this->mp->grupo_id = $papelGrupo->id;
        $this->mp->save();
        $filme = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-FLM-COL',
            'familia' => 'MP',
            'grupo_id' => $filmeGrupo->id,
            'descricao_fiscal' => 'BOPP COLETA',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'controla_lote' => true,
        ]);
        $tinta = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-TIN-COL',
            'familia' => 'MP',
            'descricao_fiscal' => 'TINTA COLETA',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'controla_lote' => false,
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $filme->id,
            'qtde' => '40.0000',
            'unidade' => 'M2',
            'custo_medio' => '4.000000',
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $tinta->id,
            'qtde' => '9.0000',
            'unidade' => 'UN',
            'custo_medio' => '2.000000',
        ]);

        $coleta = app(ProducaoColetaService::class);
        $semGrupo = new OrdemProducaoMaterial([
            'componente' => 'ACABAMENTO',
            'grupo_id' => null,
        ]);
        $this->assertSame([], $coleta->opcoesBobina($this->empresa, $semGrupo));

        $comGrupo = new OrdemProducaoMaterial([
            'componente' => 'ACABAMENTO',
            'grupo_id' => $filmeGrupo->id,
        ]);
        $ordenados = array_column($coleta->opcoesBobina($this->empresa, $comGrupo), 'produto_id');
        $this->assertSame([$filme->id], $ordenados);
        $fora = array_column($coleta->opcoesForaDoGrupo($this->empresa, $comGrupo), 'produto_id');
        $this->assertContains($this->mp->id, $fora);
        $this->assertNotContains($filme->id, $fora);
        $this->assertNotContains($tinta->id, $fora);
        $this->assertTrue($coleta->produtoEscolhaPermitido($this->empresa, $comGrupo, $filme->id));
        $this->assertFalse($coleta->produtoEscolhaPermitido($this->empresa, $comGrupo, $this->mp->id));
        $this->assertFalse($coleta->excecaoDeGrupoPermitida($this->empresa, $comGrupo, $this->mp->id, 'ok'));
        $this->assertTrue($coleta->excecaoDeGrupoPermitida($this->empresa, $comGrupo, $this->mp->id, 'Faltou o filme'));
    }

    public function test_acabamento_lista_volumes_sem_escolher_item(): void
    {
        $grupo = ProdutoGrupo::query()->create([
            'codigo' => 'MP-PAP',
            'nome' => 'Papel',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
        $this->mp->grupo_id = $grupo->id;
        $this->mp->save();
        $mat = OrdemProducaoMaterial::query()->create([
            'empresa_id' => $this->empresa->id,
            'ordem_producao_id' => $this->op->id,
            'produto_id' => null,
            'grupo_id' => $grupo->id,
            'qtde_planejada' => '12.0000',
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'M2',
            'componente' => 'ACABAMENTO',
            'origem_texto' => 'LAMINAÇÃO',
            'ordem' => 3,
        ]);

        $volumes = app(ProducaoColetaService::class)->volumesParaEscolha($this->empresa, $this->op, $mat->id);
        $ids = array_column($volumes, 'lote_id');
        $this->assertContains($this->loteVigente->id, $ids);
        $this->assertNotContains($this->emb->id, array_column($volumes, 'produto_id'));
    }

    public function test_escolha_grava_produto_sem_movimento_de_estoque(): void
    {
        Sanctum::actingAs($this->user);
        $grupo = ProdutoGrupo::query()->create([
            'codigo' => 'MP-FLM',
            'nome' => 'Filmes',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
        $this->mp->grupo_id = $grupo->id;
        $this->mp->save();
        $mat = OrdemProducaoMaterial::query()->create([
            'empresa_id' => $this->empresa->id,
            'ordem_producao_id' => $this->op->id,
            'produto_id' => null,
            'grupo_id' => $grupo->id,
            'qtde_planejada' => '12.0000',
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'M2',
            'componente' => 'ACABAMENTO',
            'origem_texto' => 'LAMINAÇÃO',
            'ordem' => 4,
        ]);
        $filme = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-FLM-ESC',
            'familia' => 'MP',
            'grupo_id' => $grupo->id,
            'descricao_fiscal' => 'BOPP ESCOLHA',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'controla_lote' => true,
        ]);
        $antes = EstoqueMovimento::query()->count();
        $saldo = (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde');

        $res = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/escolha",
            ['material_id' => $mat->id, 'produto_id' => $filme->id],
        );
        $res->assertOk();
        $this->assertSame($filme->id, (int) $mat->fresh()->produto_id);
        $this->assertSame('0.0000', (string) $mat->fresh()->qtde_requisitada);
        $this->assertSame($antes, EstoqueMovimento::query()->count());
        $this->assertSame($saldo, (string) EstoqueSaldo::query()->where('produto_id', $this->mp->id)->value('qtde'));

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/escolha",
            ['material_id' => $mat->id, 'produto_id' => $this->mp->id],
        )->assertStatus(422);
        $this->assertSame($filme->id, (int) $mat->fresh()->produto_id);

        $limpo = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/escolha",
            ['material_id' => $mat->id, 'produto_id' => null],
        );
        $limpo->assertOk();
        $this->assertNull($mat->fresh()->produto_id);

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/escolha",
            ['material_id' => $this->matCaixa->id, 'produto_id' => $this->mp->id],
        )->assertStatus(422);
    }

    public function test_fracao_de_bobina_e_recusada(): void
    {
        Sanctum::actingAs($this->user);

        $fail = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'qtde' => '50.0000',
                'volumes' => [
                    ['lote_id' => $this->loteVigente->id, 'qtde' => '50.0000'],
                ],
            ]
        );
        $fail->assertStatus(422);
        $this->assertSame('120.0000', (string) $this->loteVigente->fresh()->qtde);
        $this->assertSame('300.0000', (string) EstoqueSaldo::query()
            ->where('produto_id', $this->mp->id)
            ->value('qtde'));
    }

    public function test_metragem_pede_bobinas_inteiras_de_mil_metros(): void
    {
        Sanctum::actingAs($this->user);

        foreach ([$this->loteVencido, $this->loteVigente, $this->loteSemValidade] as $lote) {
            $lote->qtde = '0.0000';
            $lote->save();
        }
        EstoqueSaldo::query()->where('produto_id', $this->mp->id)->update(['qtde' => '1050.0000']);

        // Papel da OP = 21 cm × 1 col = 210 mm (mesma largura das bobinas).
        // 735 m² ÷ 0,210 m = 3.500 m → 4 bobinas de 1.000 m (sobra ok).
        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '21', 'colunas' => 1];
        $item->save();
        $this->matPapel->qtde_planejada = '735.0000';
        $this->matPapel->save();

        $ids = [];
        foreach (['2026-01-01', '2026-02-01', '2026-03-01', '2026-04-01', '2026-05-01'] as $i => $entrada) {
            $ids[] = $this->lote(
                'LOT-MIL-'.$i,
                '210.0000',
                $entrada,
                '2027-01-01',
                $this->endereco('P02-C01-L0'.$i, 2, 1, $i + 1),
                '210',
                '1000',
            )->id;
        }

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();
        $this->assertEqualsWithDelta(210.0, (float) $show->json('data.pedido_item.largura_mm'), 0.01);
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $volumes = collect($papel['retirada']['volumes']);
        $this->assertCount(4, $volumes);
        $this->assertSame(array_slice($ids, 0, 4), $volumes->pluck('lote_id')->all());
        $this->assertTrue($volumes->every(fn ($v) => $v['qtde_retirar'] === '210.0000'));

        $req = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            ['material_id' => $this->matPapel->id]
        );
        $req->assertOk();
        $this->assertSame('840.0000', (string) collect($req->json('data.materiais'))
            ->firstWhere('id', $this->matPapel->id)['qtde_requisitada']);
        $this->assertSame('210.0000', (string) EstoqueLote::query()->findOrFail($ids[4])->qtde);
        $this->assertSame('210.0000', (string) EstoqueSaldo::query()
            ->where('produto_id', $this->mp->id)
            ->value('qtde'));
    }

    public function test_papel_oferece_medida_exata_e_aceita_partida_mais_larga(): void
    {
        Sanctum::actingAs($this->user);

        // 5,25 cm × 4 col = 210 mm — FEFO preferência exata; 250 mm entra na faixa partida.
        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();
        $this->assertEqualsWithDelta(210.0, (float) $show->json('data.pedido_item.largura_mm'), 0.01);

        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $sugeridos = collect($papel['retirada']['volumes'])->pluck('lote_id')->all();
        $candidatos = collect($papel['retirada']['candidatos'])->keyBy('lote_id');
        $this->assertSame([$this->loteVencido->id], $sugeridos);
        $this->assertTrue($candidatos->has($this->loteSemValidade->id));
        $this->assertTrue($candidatos->has($this->loteVigente->id));
        $this->assertSame('partida', $candidatos[$this->loteVigente->id]['faixa'] ?? null);
        $this->assertNotNull($candidatos[$this->loteVigente->id]['partida_preview'] ?? null);

        $escolha = $this->withHeaders($this->h())->getJson(
            "/api/v1/ordens-producao/{$this->op->id}/volumes-escolha?material_id={$this->matPapel->id}"
        );
        $escolha->assertOk();
        $idsEscolha = collect($escolha->json('data'))->pluck('lote_id')->all();
        $this->assertContains($this->loteVencido->id, $idsEscolha);
        $this->assertContains($this->loteSemValidade->id, $idsEscolha);
        $this->assertContains($this->loteVigente->id, $idsEscolha);

        // Mais estreita que o papel continua bloqueada.
        $endEstreita = $this->endereco('P09-C01-L01', 9, 1, 1);
        $estreita = $this->lote('LOT-ESTREITA', '50.0000', '2026-02-01', '2027-01-01', $endEstreita, '180', '277.7778');
        EstoqueSaldo::query()->where('produto_id', $this->mp->id)->increment('qtde', 50);
        $larguraErrada = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $estreita->id, 'qtde' => '50.0000'],
                ],
            ]
        );
        $larguraErrada->assertStatus(422);
        $msgLargura = (string) ($larguraErrada->json('errors')['volumes.0.lote_id'][0] ?? '');
        $this->assertStringContainsString('210', $msgLargura);

        // 80 m² de volume não cobre 250 m² (metros da pista 210 mm).
        $this->matPapel->qtde_planejada = '250.0000';
        $this->matPapel->save();
        $falta = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                ],
            ]
        );
        $falta->assertStatus(422);
        $falta->assertJsonFragment([
            'volumes' => [
                'Os volumes escolhidos não cobrem a metragem da ordem. Pode sobrar bobina; não pode faltar.',
            ],
        ]);

        // Volta a necessidade; um volume 210 mm (100 m²) cobre 80 m² — sobra ok.
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();
        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        );
        $ok->assertOk();
        $papelOk = collect($ok->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        // «Passa» de comprimento na mesma medida → retorno previsto.
        $this->assertSame('sobra_comprimento', $papelOk['partida_prevista'][0]['tipo'] ?? null);
        $this->assertSame('pendente', $papelOk['partida_prevista'][0]['status'] ?? null);
    }

    public function test_partida_grava_plano_devolve_volumes_e_bloqueia_fecho(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $sai = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                ],
            ]
        );
        $sai->assertOk();
        $papel = collect($sai->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertCount(1, $papel['partida_prevista'] ?? []);
        $this->assertSame('pendente', $papel['partida_prevista'][0]['status']);
        $this->assertSame($this->loteVigente->id, (int) $papel['partida_prevista'][0]['lote_pai_id']);
        $this->assertSame('0.0000', (string) $this->loteVigente->fresh()->qtde);

        $fechoBloqueado = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/concluir",
            [
                'qtde_boa' => '1000.0000',
                'qtde_refugo' => '0',
                'materiais' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde_retorno' => '0',
                        'qtde_perda' => '0',
                    ],
                ],
            ]
        );
        $fechoBloqueado->assertStatus(422);
        $this->assertNotEmpty($fechoBloqueado->json('errors.partida_prevista.0'));

        $showDev = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papelShow = collect($showDev->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $aDev = collect($papelShow['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVigente->id);
        $this->assertNotNull($aDev);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);
        $endGuarda = $this->endereco('P05-C01-L01', 5, 1, 1);
        $locais = $this->locaisDoPlano($papel['partida_prevista'][0], $endGuarda->id);

        $devolver = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Guardar refile e sobra da partida',
                'volumes' => [
                    ['lote_id' => $this->loteVigente->id, 'qtde' => $qtdeDev],
                ],
                'locais' => $locais,
            ]
        );
        $devolver->assertOk();
        $papelDev = collect($devolver->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $plano = $papelDev['partida_prevista'][0] ?? null;
        $this->assertSame('devolvido', $plano['status'] ?? null);
        $gerados = $plano['volumes_gerados'] ?? [];
        $this->assertGreaterThanOrEqual(1, count($gerados));
        $this->assertTrue(collect($gerados)->every(
            fn ($g) => (int) ($g['endereco_id'] ?? 0) === $endGuarda->id
        ));

        $idsNovos = collect($gerados)->pluck('lote_id')->all();
        $novos = EstoqueLote::query()
            ->where('empresa_id', $this->empresa->id)
            ->whereIn('id', $idsNovos)
            ->get();
        $this->assertSame(count($gerados), $novos->count());
        $this->assertTrue($novos->every(fn (EstoqueLote $l) => bccomp((string) $l->qtde, '0', 4) > 0));
        $this->assertTrue($novos->every(fn (EstoqueLote $l) => (int) $l->endereco_id === $endGuarda->id));
        $this->assertSame('0.0000', (string) $this->loteVigente->fresh()->qtde);

        $aDevolver = collect($papelDev['retirada']['volumes_a_devolver'] ?? [])->pluck('lote_id')->all();
        $this->assertNotContains($this->loteVigente->id, $aDevolver);
    }

    public function test_passa_mesma_medida_grava_sobra_e_bloqueia_fecho(): void
    {
        Sanctum::actingAs($this->user);

        // 210 mm · necessidade 80 m² · bobina 100 m² (476,19 m) → Passa comprimento.
        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $sai = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        );
        $sai->assertOk();
        $papel = collect($sai->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertCount(1, $papel['partida_prevista'] ?? []);
        $this->assertSame('sobra_comprimento', $papel['partida_prevista'][0]['tipo'] ?? null);
        $this->assertSame('pendente', $papel['partida_prevista'][0]['status']);
        $this->assertNotNull($papel['partida_prevista'][0]['sobra'] ?? null);
        $this->assertNull($papel['partida_prevista'][0]['refile'] ?? null);

        $fecho = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/concluir",
            [
                'qtde_boa' => '1000.0000',
                'qtde_refugo' => '0',
                'materiais' => [[
                    'material_id' => $this->matPapel->id,
                    'qtde_retorno' => '0',
                    'qtde_perda' => '0',
                ]],
            ]
        );
        $fecho->assertStatus(422);

        $aDev = collect($papel['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVencido->id);
        // Refresh: volumes_a_devolver after saída.
        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papel2 = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $aDev = collect($papel2['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVencido->id);
        $this->assertNotNull($aDev);
        $this->assertSame('sobra', $aDev['faixa'] ?? null);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);

        $bobinas = $papel['partida_prevista'][0]['bobinas'] ?? [];
        $this->assertNotEmpty($bobinas);
        $this->assertSame('sobra', $bobinas[0]['tipo'] ?? null);

        $endGuarda = $this->endereco('P06-C01-L01', 6, 1, 1);
        $locais = $this->locaisDoPlano($papel['partida_prevista'][0], $endGuarda->id);

        $devolver = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Passa — devolver sobra ao estoque',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => $qtdeDev],
                ],
                'locais' => $locais,
            ]
        );
        $devolver->assertOk();
        $papelDev = collect($devolver->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertSame('devolvido', $papelDev['partida_prevista'][0]['status'] ?? null);
        // Emenda c: Passa cria volume novo; pai permanece 0.
        $this->assertSame('0.0000', (string) $this->loteVencido->fresh()->qtde);
        $gerados = $papelDev['partida_prevista'][0]['volumes_gerados'] ?? [];
        $this->assertCount(1, $gerados);
        $this->assertSame($endGuarda->id, (int) ($gerados[0]['endereco_id'] ?? 0));
        $novo = EstoqueLote::query()
            ->where('empresa_id', $this->empresa->id)
            ->where('id', (int) $gerados[0]['lote_id'])
            ->first();
        $this->assertNotNull($novo);
        $this->assertSame($qtdeDev, (string) $novo->qtde);
        $this->assertGreaterThan(0, (float) $novo->comprimento_m);
        $this->assertSame($endGuarda->id, (int) $novo->endereco_id);
        $aDevolver = collect($papelDev['retirada']['volumes_a_devolver'] ?? [])->pluck('lote_id')->all();
        $this->assertNotContains($this->loteVencido->id, $aDevolver);
    }

    public function test_devolver_passa_herda_local_do_volume_pai_sem_payload(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        )->assertOk();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $aDev = collect($papel['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVencido->id);
        $this->assertNotNull($aDev);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);
        $localPai = (int) $this->loteVencido->endereco_id;
        $this->assertGreaterThan(0, $localPai);

        // Sem «locais» no payload — motor herda o endereço do volume que saiu.
        $devolver = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Passa — herdar local do pai',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => $qtdeDev],
                ],
            ]
        );
        $devolver->assertOk();
        $papelDev = collect($devolver->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertSame('devolvido', $papelDev['partida_prevista'][0]['status'] ?? null);
        $gerados = $papelDev['partida_prevista'][0]['volumes_gerados'] ?? [];
        $this->assertCount(1, $gerados);
        $this->assertSame($localPai, (int) ($gerados[0]['endereco_id'] ?? 0));
        $novo = EstoqueLote::query()
            ->where('empresa_id', $this->empresa->id)
            ->where('id', (int) $gerados[0]['lote_id'])
            ->first();
        $this->assertNotNull($novo);
        $this->assertSame($localPai, (int) $novo->endereco_id);
    }

    public function test_payload_ui_com_qtde_soma_parcial_nao_redefine_necessidade(): void
    {
        Sanctum::actingAs($this->user);

        // 250 m² necessários; UI manda qtde = soma do único volume (80) — como o carrinho parcial.
        // Servidor deve validar contra planejada e recusar (não contra a soma do cliente).
        $this->matPapel->qtde_planejada = '250.0000';
        $this->matPapel->save();

        $fail = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '80.0000',
                        'volumes' => [
                            ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                        ],
                    ],
                ],
            ]
        );
        $fail->assertStatus(422);
        $msgCobertura = (string) ($fail->json('errors.volumes.0') ?? $fail->json('message'));
        $this->assertStringContainsString('não cobrem', $msgCobertura);
        $this->assertSame('80.0000', (string) $this->loteSemValidade->fresh()->qtde);
        $this->assertSame('0.0000', (string) $this->matPapel->fresh()->qtde_requisitada);

        // Mesmo payload com volumes que cobrem (100+80=180 < 250? não). FEFO: 100+120+80.
        // Dois volumes 210 mm: 100+80=180 ainda falta. Três: inclui 250 mm ou precisa de vigente.
        // Sem largura no PED, os três lotes entram: 100+80+120=300 ≥ 250.
        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '300.0000',
                        'volumes' => [
                            ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                            ['lote_id' => $this->loteSemValidade->id, 'qtde' => '80.0000'],
                            ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                        ],
                    ],
                ],
            ]
        );
        $ok->assertOk();
        $this->assertSame('300.0000', (string) collect($ok->json('data.materiais'))
            ->firstWhere('id', $this->matPapel->id)['qtde_requisitada']);
    }

    public function test_aguardando_material_quando_saldo_sku_sem_largura_compativel(): void
    {
        Sanctum::actingAs($this->user);

        // Papel 210 mm; volumes sem L×C não entram na coleta — saldo SKU permanece alto.
        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '21', 'colunas' => 1];
        $item->save();

        foreach ([$this->loteVencido, $this->loteVigente, $this->loteSemValidade] as $lote) {
            $lote->largura_mm = null;
            $lote->comprimento_m = null;
            $lote->save();
        }

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertNotNull($papel);
        $this->assertTrue($papel['aguardando_material']);
        $this->assertFalse($papel['retirada']['suficiente']);
        $this->assertSame([], $papel['retirada']['volumes']);
        $this->assertSame([], $papel['retirada']['candidatos']);
        $this->assertSame('0.0000', $papel['qtde_disponivel']);
        $this->assertTrue($show->json('data.disponibilidade.aguardando_material'));
    }

    public function test_sem_aguardando_quando_volume_na_largura_cobre(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '21', 'colunas' => 1];
        $item->save();

        // Só a bobina vigente com L=210 mm e área suficiente; as outras ficam fora da faixa.
        $this->loteVencido->largura_mm = '180.00';
        $this->loteVencido->save();
        $this->loteVigente->largura_mm = '210.00';
        $this->loteVigente->comprimento_m = '571.4286';
        $this->loteVigente->qtde = '120.0000';
        $this->loteVigente->save();
        $this->loteSemValidade->largura_mm = '180.00';
        $this->loteSemValidade->save();

        $this->matPapel->qtde_planejada = '100.0000';
        $this->matPapel->save();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertNotNull($papel);
        $this->assertFalse($papel['aguardando_material']);
        $this->assertTrue($papel['retirada']['suficiente']);
        $this->assertNotEmpty($papel['retirada']['volumes']);
        $this->assertSame([$this->loteVigente->id], collect($papel['retirada']['volumes'])->pluck('lote_id')->all());
        $this->assertSame('120.0000', $papel['qtde_disponivel']);
    }

    public function test_devolver_partida_sem_locais_recusa_quando_pai_sem_endereco(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $sai = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                ],
            ]
        );
        $sai->assertOk();
        $papel = collect($sai->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papelShow = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $aDev = collect($papelShow['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVigente->id);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);

        // Pai sem origem: herança não cobre — payload sem «locais» continua 422.
        $this->loteVigente->endereco_id = null;
        $this->loteVigente->save();

        $semLocal = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Guardar sem local',
                'volumes' => [
                    ['lote_id' => $this->loteVigente->id, 'qtde' => $qtdeDev],
                ],
            ]
        );
        $semLocal->assertStatus(422);
        $this->assertNotEmpty($semLocal->json('errors.locais.0'));
        $this->assertSame('pendente', $papel['partida_prevista'][0]['status'] ?? null);
    }

    public function test_devolver_passa_preserva_volumes_gerados_quando_zera_fora(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $sai = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        );
        $sai->assertOk();
        $papel = collect($sai->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $plano = $papel['partida_prevista'][0] ?? null;
        $this->assertSame('pendente', $plano['status'] ?? null);

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papelShow = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $aDev = collect($papelShow['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVencido->id);
        $this->assertNotNull($aDev);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);

        $endGuarda = $this->endereco('P07-C01-L01', 7, 1, 1);
        $locais = $this->locaisDoPlano($plano, $endGuarda->id);

        $devolver = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Passa — guardar',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => $qtdeDev],
                ],
                'locais' => $locais,
            ]
        );
        $devolver->assertOk();
        $papelDev = collect($devolver->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $gerados = collect($papelDev['partida_prevista'] ?? [])
            ->where('status', 'devolvido')
            ->flatMap(fn ($p) => $p['volumes_gerados'] ?? [])
            ->values()
            ->all();
        $this->assertNotEmpty($gerados);
        $loteGerado = (int) ($gerados[0]['lote_id'] ?? 0);
        $this->assertGreaterThan(0, $loteGerado);

        // Pai partido some de volumes_a_devolver; o ramo novaReq≤0 usa partidaPreservarHistorico.
        // Regressão do wipe antigo (só pendente): devolvido + volumes_gerados têm de sobreviver.
        $svc = app(\App\Services\Producao\OrdemProducaoService::class);
        $ref = new \ReflectionMethod($svc, 'partidaPreservarHistorico');
        $preserved = $ref->invoke($svc, array_merge(
            is_array($papelDev['partida_prevista'] ?? null) ? $papelDev['partida_prevista'] : [],
            [['status' => 'pendente', 'lote_pai_id' => 999999]],
        ));
        $this->assertNotNull($preserved);
        $this->assertFalse(collect($preserved)->contains(
            fn ($p) => ($p['status'] ?? '') === 'pendente'
        ));
        $still = collect($preserved)
            ->where('status', 'devolvido')
            ->flatMap(fn ($p) => $p['volumes_gerados'] ?? [])
            ->values()
            ->all();
        $this->assertNotEmpty($still);
        $this->assertSame($loteGerado, (int) ($still[0]['lote_id'] ?? 0));
        $this->assertSame($endGuarda->id, (int) ($still[0]['endereco_id'] ?? 0));

        // Persistência: GET após devolver ainda expõe IDs para o CTA de etiquetas.
        $show2 = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papelGet = collect($show2->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $fromGet = collect($papelGet['partida_prevista'] ?? [])
            ->where('status', 'devolvido')
            ->flatMap(fn ($p) => $p['volumes_gerados'] ?? [])
            ->pluck('lote_id')
            ->all();
        $this->assertContains($loteGerado, $fromGet);
    }

    public function test_avaria_parcial_do_volume_nao_marca_avariado_total(): void
    {
        Sanctum::actingAs($this->user);

        $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/confirmar",
            [
                'linhas' => [
                    [
                        'material_id' => $this->matPapel->id,
                        'qtde' => '220.0000',
                        'volumes' => [
                            ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                            ['lote_id' => $this->loteVigente->id, 'qtde' => '120.0000'],
                        ],
                    ],
                ],
            ]
        )->assertOk();

        $av = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/avaria",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Rasgo parcial na mesa',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '30.0000'],
                ],
            ]
        );
        $av->assertOk();
        $papel = collect($av->json('data.materiais'))->firstWhere('id', $this->matPapel->id);
        $this->assertSame('30.0000', $papel['qtde_avaria']);
        $this->assertSame($this->loteVencido->id, (int) $papel['avaria_lotes'][0]['lote_id']);
        $this->assertSame('30.0000', (string) $papel['avaria_lotes'][0]['qtde']);
        $baixado = collect($papel['retirada']['volumes_baixados'])->firstWhere('lote_id', $this->loteVencido->id);
        $this->assertFalse($baixado['avariado']);
        $this->assertSame('30.0000', (string) ($baixado['qtde_avaria'] ?? '0'));
        // Ainda fora para devolver o restante do volume (100 − 30).
        $aDev = collect($papel['retirada']['volumes_a_devolver'])->firstWhere('lote_id', $this->loteVencido->id);
        $this->assertNotNull($aDev);
        $this->assertEqualsWithDelta(70.0, (float) $aDev['qtde_retirar'], 0.01);
        // Sem plano de partida: avaria pede complementar.
        $this->assertTrue($papel['precisa_complementar']);
    }

    public function test_avaria_na_passa_reduz_sobra_sem_complementar(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $sai = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        );
        $sai->assertOk();
        $papel = collect($sai->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $plano = $papel['partida_prevista'][0] ?? null;
        $this->assertSame('pendente', $plano['status'] ?? null);
        $sobraAntes = (float) ($plano['sobra']['qtde'] ?? 0);
        $prodAntes = (float) ($plano['area_consumida'] ?? 0);
        $this->assertGreaterThan(10.0, $sobraAntes);

        $av = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/avaria",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Rasgo na Passa',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '10.0000'],
                ],
            ]
        );
        $av->assertOk();
        $papelAv = collect($av->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertFalse($papelAv['precisa_complementar']);
        $planoAv = $papelAv['partida_prevista'][0] ?? null;
        $this->assertSame('pendente', $planoAv['status'] ?? null);
        $this->assertEqualsWithDelta($sobraAntes - 10.0, (float) ($planoAv['sobra']['qtde'] ?? 0), 0.02);
        $this->assertEqualsWithDelta($prodAntes, (float) ($planoAv['area_consumida'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(10.0, (float) ($planoAv['avaria_aplicada']['qtde'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(10.0, (float) ($planoAv['avaria_aplicada']['baldes']['sobra'] ?? 0), 0.02);
        $this->assertEqualsWithDelta(0.0, (float) ($planoAv['avaria_aplicada']['baldes']['producao'] ?? 0), 0.02);

        $aDev = collect($papelAv['retirada']['volumes_a_devolver'] ?? [])
            ->firstWhere('lote_id', $this->loteVencido->id);
        $this->assertNotNull($aDev);
        $qtdeDev = (string) ($aDev['qtde_partida_retorno'] ?? $aDev['qtde_retirar']);
        $this->assertEqualsWithDelta($sobraAntes - 10.0, (float) $qtdeDev, 0.02);

        $endGuarda = $this->endereco('P08-C01-L01', 8, 1, 1);
        $locais = $this->locaisDoPlano($planoAv, $endGuarda->id);
        $devolver = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/devolver",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Passa reduzida após perda',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => $qtdeDev],
                ],
                'locais' => $locais,
            ]
        );
        $devolver->assertOk();
        $papelDev = collect($devolver->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $gerados = $papelDev['partida_prevista'][0]['volumes_gerados'] ?? [];
        $this->assertCount(1, $gerados);
        $novo = EstoqueLote::query()->where('id', (int) $gerados[0]['lote_id'])->first();
        $this->assertNotNull($novo);
        $this->assertEqualsWithDelta((float) $qtdeDev, (float) $novo->qtde, 0.02);
    }

    public function test_avaria_alem_da_passa_feriu_producao_pede_complementar(): void
    {
        Sanctum::actingAs($this->user);

        $item = PedidoItem::query()->findOrFail($this->op->pedido_item_id);
        $item->especificacao = ['largura_cm' => '5.25', 'colunas' => 4];
        $item->save();
        $this->matPapel->qtde_planejada = '80.0000';
        $this->matPapel->save();

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => '100.0000'],
                ],
            ]
        )->assertOk();

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $papel = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $sobra = (float) ($papel['partida_prevista'][0]['sobra']['qtde'] ?? 0);
        $this->assertGreaterThan(0.0, $sobra);

        // Passa + um pedaço da produção.
        $qAvaria = number_format($sobra + 5.0, 4, '.', '');
        $av = $this->withHeaders($this->h())->postJson(
            "/api/v1/estoque/retiradas/{$this->op->id}/avaria",
            [
                'material_id' => $this->matPapel->id,
                'motivo' => 'Perda grande na mesa',
                'volumes' => [
                    ['lote_id' => $this->loteVencido->id, 'qtde' => $qAvaria],
                ],
            ]
        );
        $av->assertOk();
        $papelAv = collect($av->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertTrue($papelAv['precisa_complementar']);
        $plano = $papelAv['partida_prevista'][0] ?? null;
        $this->assertNull($plano['sobra'] ?? null);
        $this->assertLessThan(80.0, (float) ($plano['area_consumida'] ?? 80));
        $this->assertGreaterThan(0.0, (float) ($plano['avaria_aplicada']['baldes']['producao'] ?? 0));
        $this->assertEqualsWithDelta(
            (float) $qAvaria,
            (float) ($plano['avaria_aplicada']['qtde'] ?? 0),
            0.02
        );
    }
}
