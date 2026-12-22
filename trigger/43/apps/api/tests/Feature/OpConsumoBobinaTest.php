<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EstoqueEndereco;
use App\Models\EstoqueLote;
use App\Models\EstoqueSaldo;
use App\Models\Orcamento;
use App\Models\OrdemProducao;
use App\Models\OrdemProducaoMaterial;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Financeiro\AdiantamentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Consumo previsto × real da bobina antes de devolver (ADR partida emenda 2026-12-22e).
 */
class OpConsumoBobinaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $user;

    private Produto $mp;

    private OrdemProducao $op;

    private OrdemProducaoMaterial $matPapel;

    private EstoqueLote $lote;

    private EstoqueEndereco $end;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['producao.ler', 'producao.escrever', 'estoque.ler', 'estoque.escrever'] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-CONS1',
            'razao_social' => 'Consumo Bobina',
            'nome_fantasia' => 'Consumo',
            'cnpj' => '11222333000181',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-CONS1',
            'razao_social' => 'CLIENTE CONSUMO',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
        ]);

        $this->mp = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-PAP-CONS',
            'familia' => 'MP',
            'descricao_fiscal' => 'PAPEL CONSUMO',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
            'custo_medio' => '8.000000',
            'controla_lote' => true,
            'controla_validade' => true,
        ]);

        $this->end = EstoqueEndereco::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'P01-C01-L01',
            'prateleira' => 1,
            'coluna' => 1,
            'vao' => 1,
            'largura_m' => EstoqueEndereco::LARGURA_M,
            'profundidade_m' => EstoqueEndereco::PROFUNDIDADE_M,
            'altura_m' => EstoqueEndereco::ALTURA_M,
            'ativo' => true,
        ]);

        $this->lote = EstoqueLote::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $this->mp->id,
            'codigo' => 'LOT-CONS',
            'qtde' => '100.0000',
            'unidade' => 'M2',
            'data_entrada' => '2026-01-10',
            'data_validade' => '2027-06-01',
            'origem_tipo' => EstoqueLote::ORIGEM_VIRADA,
            'largura_mm' => '210',
            'comprimento_m' => '476.1905',
            'endereco_id' => $this->end->id,
        ]);

        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $this->mp->id,
            'qtde' => '100.0000',
            'unidade' => 'M2',
            'custo_medio' => '8.000000',
        ]);

        $orc = Orcamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => 91,
            'codigo' => 'ORC-2026-00091',
            'versao' => 1,
            'parceiro_id' => $parceiro->id,
            'cliente_nome' => 'CLIENTE CONSUMO',
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => AdiantamentoService::FIN_LIBERADO,
            'input_snapshot' => [],
            'result_snapshot' => [],
            'tolerancia_qtd_pct' => 20,
        ]);

        $pedido = Pedido::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PED-2026-CONS1',
            'orcamento_id' => $orc->id,
            'parceiro_id' => $parceiro->id,
            'status' => Pedido::STATUS_EM_PRODUCAO,
            'tolerancia_qtd_pct' => '20',
        ]);

        $item = PedidoItem::query()->create([
            'empresa_id' => $this->empresa->id,
            'pedido_id' => $pedido->id,
            'ordem' => 1,
            'descricao' => 'Etiqueta consumo',
            'necessidade' => PedidoItem::NEC_PRODUCAO,
            'familia_fiscal' => 'PA-ETQ',
            'unidade' => 'UN',
            'qtde_pedida' => '1000.0000',
            'status' => PedidoItem::STATUS_EM_PRODUCAO,
            'especificacao' => ['largura_cm' => '21', 'colunas' => 1],
        ]);

        $this->op = OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-CONS1',
            'pedido_id' => $pedido->id,
            'pedido_item_id' => $item->id,
            'status' => OrdemProducao::STATUS_ABERTA,
            'qtde_planejada' => '1000.0000',
        ]);

        $this->matPapel = OrdemProducaoMaterial::query()->create([
            'empresa_id' => $this->empresa->id,
            'ordem_producao_id' => $this->op->id,
            'produto_id' => $this->mp->id,
            'qtde_planejada' => '80.0000',
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'M2',
            'componente' => 'PAPEL',
            'ordem' => 1,
        ]);

        $this->user = User::query()->create([
            'codigo' => 'USR-CONS1',
            'name' => 'Op Consumo',
            'email' => 'consumo@test.local',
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

    private function sairBobina(): array
    {
        Sanctum::actingAs($this->user);
        $sai = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/requisitar",
            [
                'material_id' => $this->matPapel->id,
                'volumes' => [
                    ['lote_id' => $this->lote->id, 'qtde' => '100.0000'],
                ],
            ]
        );
        $sai->assertOk();

        return collect($sai->json('data.materiais'))->firstWhere('componente', 'PAPEL');
    }

    public function test_saida_expoe_consumo_previsto_sem_exigir_acerto(): void
    {
        $papel = $this->sairBobina();
        $this->assertTrue((bool) ($papel['consumo_bobina']['aplica'] ?? false));
        $this->assertFalse((bool) ($papel['consumo_bobina']['confirmado'] ?? true));
        $this->assertNotEmpty($papel['consumo_bobina']['metros_previsto'] ?? null);
        $this->assertSame('pendente', $papel['partida_prevista'][0]['status'] ?? null);
        $this->assertSame('0.0000', (string) $this->lote->fresh()->qtde);
    }

    public function test_metro_real_menor_aumenta_sobra_e_get_nao_reidrata_previsto(): void
    {
        $papel = $this->sairBobina();
        $previsto = (float) ($papel['consumo_bobina']['metros_previsto'] ?? 0);
        $this->assertGreaterThan(10.0, $previsto);
        $sobraPrev = (float) ($papel['partida_prevista'][0]['sobra']['qtde'] ?? 0);

        $real = number_format($previsto - 20, 2, '.', '');
        $acerto = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/consumo-bobina",
            [
                'material_id' => $this->matPapel->id,
                'origem' => 'real',
                'metros' => $real,
                'motivo' => 'Sobrou ponta na mesa',
            ]
        );
        $acerto->assertOk();
        $papelAcerto = collect($acerto->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertTrue((bool) ($papelAcerto['consumo_bobina']['confirmado'] ?? false));
        $this->assertSame('real', $papelAcerto['consumo_bobina']['origem'] ?? null);
        $this->assertEqualsWithDelta((float) $real, (float) ($papelAcerto['consumo_bobina']['metros_efetivo'] ?? 0), 0.05);
        $sobraReal = (float) ($papelAcerto['partida_prevista'][0]['sobra']['qtde'] ?? 0);
        $this->assertGreaterThan($sobraPrev, $sobraReal);
        $this->assertSame('0.0000', (string) $this->lote->fresh()->qtde);

        $show = $this->withHeaders($this->h())->getJson("/api/v1/ordens-producao/{$this->op->id}");
        $show->assertOk();
        $papelGet = collect($show->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertEqualsWithDelta($sobraReal, (float) ($papelGet['partida_prevista'][0]['sobra']['qtde'] ?? 0), 0.02);
        $this->assertSame('real', $papelGet['partida_prevista'][0]['consumo_origem'] ?? null);
    }

    public function test_metro_real_sem_motivo_recusa_quando_difere_do_previsto(): void
    {
        $papel = $this->sairBobina();
        $previsto = (float) ($papel['consumo_bobina']['metros_previsto'] ?? 0);
        $real = number_format(max(1, $previsto - 15), 2, '.', '');

        $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/consumo-bobina",
            [
                'material_id' => $this->matPapel->id,
                'origem' => 'real',
                'metros' => $real,
            ]
        )->assertStatus(422);
    }

    public function test_manter_previsto_confirma_sem_mudar_sobra(): void
    {
        $papel = $this->sairBobina();
        $sobra = (string) ($papel['partida_prevista'][0]['sobra']['qtde'] ?? '');

        $ok = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/consumo-bobina",
            [
                'material_id' => $this->matPapel->id,
                'origem' => 'previsto',
            ]
        );
        $ok->assertOk();
        $papelOk = collect($ok->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $this->assertTrue((bool) ($papelOk['consumo_bobina']['confirmado'] ?? false));
        $this->assertSame('previsto', $papelOk['consumo_bobina']['origem'] ?? null);
        $this->assertEqualsWithDelta(
            (float) $sobra,
            (float) ($papelOk['partida_prevista'][0]['sobra']['qtde'] ?? 0),
            0.02
        );
    }

    public function test_consumo_real_cobre_a_bobina_libera_fecho_sem_devolver(): void
    {
        $papel = $this->sairBobina();
        $teto = (string) ($papel['consumo_bobina']['metros_teto'] ?? '');
        $this->assertNotSame('', $teto);

        $acerto = $this->withHeaders($this->h())->postJson(
            "/api/v1/ordens-producao/{$this->op->id}/consumo-bobina",
            [
                'material_id' => $this->matPapel->id,
                'origem' => 'real',
                'metros' => $teto,
                'motivo' => 'Rodou a bobina inteira',
            ]
        );
        $acerto->assertOk();
        $papelAcerto = collect($acerto->json('data.materiais'))->firstWhere('componente', 'PAPEL');
        $pendentes = collect($papelAcerto['partida_prevista'] ?? [])
            ->filter(fn ($p) => ($p['status'] ?? '') === 'pendente');
        $this->assertCount(0, $pendentes);
        $this->assertTrue(
            collect($papelAcerto['partida_prevista'] ?? [])
                ->contains(fn ($p) => ($p['status'] ?? '') === 'consumido')
        );

        $fecho = $this->withHeaders($this->h())->postJson(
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
        $this->assertArrayNotHasKey('partida_prevista', $fecho->json('errors') ?? []);
        $this->assertNotSame(
            'Há sobra a devolver («Passa» / partida). Devolva em A buscar ou confirme «usou tudo» com motivo.',
            $fecho->json('errors.partida_prevista.0')
        );
    }
}
