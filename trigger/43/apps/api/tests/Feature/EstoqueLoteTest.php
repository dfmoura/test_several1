<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EstoqueEndereco;
use App\Models\EstoqueLote;
use App\Models\EstoqueMovimentoItem;
use App\Models\EstoqueSaldo;
use App\Models\NaturezaGerencial;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Services\Estoque\EstoqueSaldoWriter;
use App\Services\Estoque\EstoqueViradaService;
use App\Support\ProdutoLotePolitica;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * BL-045 — lote / entrada / validade. SKU sem flag permanece como antes.
 */
class EstoqueLoteTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $operador;

    private User $aprovador;

    private Parceiro $fornecedor;

    private NaturezaGerencial $nat506;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'compras.ler', 'compras.escrever',
            'estoque.ler', 'estoque.escrever', 'estoque.aprovar',
            'financeiro.ler', 'financeiro.escrever',
        ] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-LOT1',
            'razao_social' => 'Empresa Lote',
            'nome_fantasia' => 'Lote',
            'cnpj' => '33444555000101',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $this->nat506 = NaturezaGerencial::query()->create([
            'codigo' => '5.06',
            'codigo_exibicao' => 'NAT-5.06',
            'grupo' => 5,
            'nivel' => 2,
            'nome' => 'Pagamento a fornecedor de estoque',
            'aceita_lancamento' => true,
            'ativo' => true,
            'ordenacao' => 506,
        ]);

        $this->fornecedor = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-LOT1',
            'tipo_pessoa' => 'PJ',
            'razao_social' => 'Fornecedor Lotes',
            'papel_fornecedor' => true,
            'situacao' => 'ATIVO',
            'cadastro_fiscal_completo' => true,
        ]);

        $this->operador = User::query()->create([
            'name' => 'Op Lote',
            'email' => 'op.lote@test.local',
            'password' => 'secret',
            'codigo' => 'USR-LOT1',
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->operador->givePermissionTo([
            'compras.ler', 'compras.escrever',
            'estoque.ler', 'estoque.escrever',
            'financeiro.ler', 'financeiro.escrever',
        ]);
        $this->operador->empresas()->attach($this->empresa->id, ['padrao' => true]);

        $this->aprovador = User::query()->create([
            'name' => 'Apr Lote',
            'email' => 'apr.lote@test.local',
            'password' => 'secret',
            'codigo' => 'USR-LOT2',
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->aprovador->givePermissionTo(['estoque.ler', 'estoque.escrever', 'estoque.aprovar']);
        $this->aprovador->empresas()->attach($this->empresa->id, ['padrao' => true]);
    }

    public function test_politica_grupo_substrato_e_embalagem(): void
    {
        $pap = ProdutoLotePolitica::paraGrupo('MP-PAP');
        $this->assertTrue($pap['controla_lote']);
        $this->assertTrue($pap['controla_validade']);
        $this->assertSame(548, $pap['prazo_validade_dias']);

        $tub = ProdutoLotePolitica::paraGrupo('EMB-TUB');
        $this->assertFalse($tub['controla_lote']);
        $this->assertFalse($tub['controla_validade']);

        $ret = ProdutoLotePolitica::paraGrupo('MP-RET');
        $this->assertTrue($ret['controla_lote']);
        $this->assertFalse($ret['controla_validade']);
    }

    public function test_sku_sem_lote_recebe_sem_exigir_codigo(): void
    {
        Sanctum::actingAs($this->operador);
        $produto = $this->criarProduto('EMB-CX-001', 'EMB', 'EMB-CX', false, false);
        $ocItemId = $this->abrirOc($produto, '10.0000', '5.000000');

        $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->postJson("/api/v1/ordens-compra/{$this->ultimaOcId()}/receber", [
                'vencimento' => '2026-09-01',
                'itens' => [
                    ['ordem_compra_item_id' => $ocItemId, 'qtde_recebida' => '10.0000'],
                ],
            ])
            ->assertCreated();

        $this->assertSame(0, EstoqueLote::query()->where('produto_id', $produto->id)->count());
        $this->assertSame(
            '10.0000',
            (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde')
        );
    }

    public function test_sku_com_lote_exige_codigo_e_grava_entrada_validade(): void
    {
        Sanctum::actingAs($this->operador);
        $produto = $this->criarProduto('MP-PAP-004', 'MP', 'MP-PAP', true, true, 548);
        $ocItemId = $this->abrirOc($produto, '20.0000', '8.000000');

        $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->postJson("/api/v1/ordens-compra/{$this->ultimaOcId()}/receber", [
                'vencimento' => '2026-09-01',
                'nf_data' => '2026-08-01',
                'itens' => [
                    ['ordem_compra_item_id' => $ocItemId, 'qtde_recebida' => '20.0000'],
                ],
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['itens.0.lote_codigo']);

        $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->postJson("/api/v1/ordens-compra/{$this->ultimaOcId()}/receber", [
                'vencimento' => '2026-09-01',
                'nf_numero' => '9001',
                'nf_data' => '2026-08-01',
                'itens' => [
                    [
                        'ordem_compra_item_id' => $ocItemId,
                        'qtde_recebida' => '20.0000',
                        'lote_codigo' => 'COL-24081',
                        'lote_data_entrada' => '2026-08-01',
                        'lote_data_validade' => '2027-08-01',
                    ],
                ],
            ])
            ->assertCreated()
            ->assertJsonPath('data.itens.0.lote.codigo', 'COL-24081');

        $lote = EstoqueLote::query()->where('produto_id', $produto->id)->firstOrFail();
        $this->assertSame('COL-24081', $lote->codigo);
        $this->assertSame('20.0000', (string) $lote->qtde);
        $this->assertSame('2026-08-01', $lote->data_entrada->format('Y-m-d'));
        $this->assertSame('2027-08-01', $lote->data_validade->format('Y-m-d'));
        $this->assertSame(
            '20.0000',
            (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde')
        );
    }

    public function test_saida_fefo_consome_lote_que_vence_primeiro(): void
    {
        $produto = $this->criarProduto('MP-TIN-001', 'MP', 'MP-TIN', true, true, 365);
        $writer = app(EstoqueSaldoWriter::class);

        $writer->aplicarEntrada($this->empresa, $produto, '8.0000', '80.00', [
            'codigo' => 'TIN-NOVO',
            'data_entrada' => '2026-07-01',
            'data_validade' => '2027-07-01',
        ]);
        $writer->aplicarEntrada($this->empresa, $produto, '5.0000', '50.00', [
            'codigo' => 'TIN-VELHO',
            'data_entrada' => '2026-01-01',
            'data_validade' => '2026-09-01',
        ]);

        $saida = $writer->aplicarSaida($this->empresa, $produto, '6.0000');
        $this->assertCount(2, $saida['alocacoes']);

        $velho = EstoqueLote::query()->where('codigo', 'TIN-VELHO')->firstOrFail();
        $novo = EstoqueLote::query()->where('codigo', 'TIN-NOVO')->firstOrFail();
        $this->assertSame('0.0000', (string) $velho->qtde);
        $this->assertSame('7.0000', (string) $novo->qtde);
        $this->assertSame(
            '7.0000',
            (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde')
        );
    }

    public function test_virada_gera_lotes_quando_sku_controla(): void
    {
        $this->criarProduto('MP-CLD-001', 'MP', 'MP-CLD', true, true, 730);
        $endereco = EstoqueEndereco::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'L0001',
            'ativo' => true,
        ]);

        $result = app(EstoqueViradaService::class)->popular(
            $this->empresa,
            $this->operador,
            $this->aprovador,
            ['incluir_demos' => false, 'set_minimos' => false, 'endereco_id' => $endereco->id]
        );

        $this->assertSame(0, $result['erros']);
        $this->assertGreaterThanOrEqual(1, $result['aplicados']);

        $produto = Produto::query()->where('codigo', 'MP-CLD-001')->firstOrFail();
        $lotes = EstoqueLote::query()->where('produto_id', $produto->id)->get();
        $this->assertGreaterThanOrEqual(1, $lotes->count());
        $this->assertTrue($lotes->every(fn (EstoqueLote $l) => (int) $l->endereco_id === (int) $endereco->id));
        $soma = $lotes->reduce(
            fn (string $acc, EstoqueLote $l) => bcadd($acc, (string) $l->qtde, 4),
            '0'
        );
        $this->assertSame(
            (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde'),
            $soma
        );
    }

    public function test_backfill_amarra_lotes_sem_alterar_saldo_cm_nem_criar_mov(): void
    {
        $produto = $this->criarProduto('MP-PAP-002', 'MP', 'MP-PAP', false, false, null);
        app(EstoqueSaldoWriter::class)->aplicarEntrada($this->empresa, $produto, '60.0000', '120.00');

        $produto->controla_lote = true;
        $produto->controla_validade = true;
        $produto->prazo_validade_dias = 548;
        $produto->save();

        $saldoAntes = (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde');
        $cmAntes = (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('custo_medio');
        $movsAntes = EstoqueMovimentoItem::query()->where('produto_id', $produto->id)->count();
        $this->assertSame(0, EstoqueLote::query()->where('produto_id', $produto->id)->count());

        $result = app(EstoqueViradaService::class)->popular(
            $this->empresa,
            $this->operador,
            $this->aprovador,
            ['incluir_demos' => false, 'set_minimos' => false]
        );

        $this->assertSame(0, $result['erros']);
        $linha = collect($result['itens'])->firstWhere('codigo', 'MP-PAP-002');
        $this->assertSame('aplicado', $linha['acao'] ?? null);
        $this->assertSame('backfill_lotes', $linha['fonte'] ?? null);

        $this->assertSame(
            $saldoAntes,
            (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde')
        );
        $this->assertSame(
            $cmAntes,
            (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('custo_medio')
        );
        $this->assertSame(
            $movsAntes,
            EstoqueMovimentoItem::query()->where('produto_id', $produto->id)->count()
        );

        $lotes = EstoqueLote::query()->where('produto_id', $produto->id)->get();
        $this->assertGreaterThanOrEqual(1, $lotes->count());
        $soma = $lotes->reduce(
            fn (string $acc, EstoqueLote $l) => bcadd($acc, (string) $l->qtde, 4),
            '0'
        );
        $this->assertSame($saldoAntes, $soma);
        $this->assertTrue($lotes->every(
            fn (EstoqueLote $l) => $l->origem_tipo === EstoqueLote::ORIGEM_BACKFILL
        ));
    }

    public function test_consulta_lotes_isolada_por_emp(): void
    {
        Sanctum::actingAs($this->operador);
        $produto = $this->criarProduto('MP-PAP-001', 'MP', 'MP-PAP', true, true, 548);
        app(EstoqueSaldoWriter::class)->aplicarEntrada($this->empresa, $produto, '3.0000', '30.00', [
            'codigo' => 'EMP1-L1',
            'data_entrada' => '2026-08-01',
            'data_validade' => '2027-08-01',
        ]);

        $outra = Empresa::query()->create([
            'codigo' => 'EMP-LOT2',
            'razao_social' => 'Outra EMP',
            'cnpj' => '44555666000112',
            'situacao' => 'ATIVA',
        ]);
        $this->operador->empresas()->attach($outra->id);

        $this->withHeaders(['X-Empresa-Id' => (string) $outra->id])
            ->getJson('/api/v1/estoque/lotes')
            ->assertOk()
            ->assertJsonCount(0, 'data');

        $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->getJson('/api/v1/estoque/lotes')
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonPath('data.0.codigo', 'EMP1-L1');
    }

    public function test_consulta_saldos_traz_grupo_e_consolidado_por_faixa(): void
    {
        Sanctum::actingAs($this->operador);
        $produto = $this->criarProduto('MP-PAP-091', 'MP', 'MP-PAP', true, true, 548);
        $produto->update(['descricao_comercial' => 'Couché 90 g — consolidado']);

        $writer = app(EstoqueSaldoWriter::class);
        $writer->aplicarEntrada($this->empresa, $produto, '10.0000', '50.00', [
            'codigo' => 'VOL-A',
            'data_entrada' => '2026-08-01',
            'data_validade' => '2027-08-01',
            'largura_mm' => '210.000',
            'comprimento_m' => '1000.000',
        ]);
        $writer->aplicarEntrada($this->empresa, $produto, '10.0000', '50.00', [
            'codigo' => 'VOL-B',
            'data_entrada' => '2026-08-02',
            'data_validade' => '2027-08-02',
            'largura_mm' => '210.000',
            'comprimento_m' => '1020.000',
        ]);

        $res = $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->getJson('/api/v1/estoque/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.produto.codigo', 'MP-PAP-091')
            ->assertJsonPath('data.0.produto.familia', 'MP')
            ->assertJsonPath('data.0.produto.grupo', 'MP-PAP')
            ->assertJsonPath('data.0.produto.descricao_comercial', 'Couché 90 g — consolidado')
            ->assertJsonPath('data.0.lotes_count', 2);

        $faixas = $res->json('data.0.volumes_por_qtde');
        $this->assertIsArray($faixas);
        $this->assertCount(2, $faixas);
        $dims = collect($faixas)->pluck('comprimento_m')->sort()->values()->all();
        $this->assertSame(['1000.00', '1020.00'], $dims);
    }

    public function test_consulta_saldos_posicao_soma_quantidade_por_dimensao(): void
    {
        Sanctum::actingAs($this->operador);
        $produto = $this->criarProduto('MP-PAP-092', 'MP', 'MP-PAP', true, true, 548);
        $writer = app(EstoqueSaldoWriter::class);

        $writer->aplicarEntrada($this->empresa, $produto, '10.0000', '50.00', [
            'codigo' => 'VOL-DIM-A',
            'data_entrada' => '2026-08-01',
            'data_validade' => '2027-08-01',
            'largura_mm' => '210.000',
            'comprimento_m' => '1000.000',
        ]);
        $writer->aplicarEntrada($this->empresa, $produto, '5.5000', '50.00', [
            'codigo' => 'VOL-DIM-B',
            'data_entrada' => '2026-08-02',
            'data_validade' => '2027-08-02',
            'largura_mm' => '210.000',
            'comprimento_m' => '1000.000',
        ]);
        $writer->aplicarEntrada($this->empresa, $produto, '8.0000', '50.00', [
            'codigo' => 'VOL-DIM-C',
            'data_entrada' => '2026-08-03',
            'data_validade' => '2027-08-03',
            'largura_mm' => '210.000',
            'comprimento_m' => '1020.000',
        ]);

        $res = $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->getJson('/api/v1/estoque/saldos')
            ->assertOk()
            ->assertJsonPath('data.0.produto.codigo', 'MP-PAP-092')
            ->assertJsonPath('data.0.qtde', '23.5000');

        $posicao = collect($res->json('data.0.saldos_por_dimensao'));
        $this->assertCount(2, $posicao);

        $mil = $posicao->firstWhere('comprimento_m', '1000.00');
        $this->assertNotNull($mil);
        $this->assertSame('15.5000', $mil['qtde']);
        $this->assertSame(2, $mil['volumes']);
        $this->assertNull($mil['locais'][0]['codigo']);
        $this->assertSame('15.5000', $mil['locais'][0]['qtde']);

        $milVinte = $posicao->firstWhere('comprimento_m', '1020.00');
        $this->assertNotNull($milVinte);
        $this->assertSame('8.0000', $milVinte['qtde']);
        $this->assertSame(1, $milVinte['volumes']);
    }

    public function test_consulta_saldos_omite_zerados_na_posicao(): void
    {
        Sanctum::actingAs($this->operador);
        $comSaldo = $this->criarProduto('MP-PAP-093', 'MP', 'MP-PAP', true, true, 548);
        $zerado = $this->criarProduto('MP-PAP-094', 'MP', 'MP-PAP', true, true, 549);

        app(EstoqueSaldoWriter::class)->aplicarEntrada($this->empresa, $comSaldo, '3.0000', '10.00', [
            'codigo' => 'VOL-OK',
            'data_entrada' => '2026-08-01',
            'data_validade' => '2027-08-01',
        ]);

        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $zerado->id,
            'qtde' => '0.0000',
            'unidade' => 'M2',
            'custo_medio' => '0.000000',
        ]);

        $lista = $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->getJson('/api/v1/estoque/saldos')
            ->assertOk()
            ->json('data');

        $codigos = collect($lista)->pluck('produto.codigo')->all();
        $this->assertContains('MP-PAP-093', $codigos);
        $this->assertNotContains('MP-PAP-094', $codigos);

        $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->getJson('/api/v1/estoque/saldos?produto_id='.$zerado->id)
            ->assertOk()
            ->assertJsonPath('data.0.produto.codigo', 'MP-PAP-094')
            ->assertJsonPath('data.0.qtde', '0.0000');

        EstoqueLote::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $zerado->id,
            'codigo' => 'VOL-ZERO',
            'data_entrada' => '2026-08-01',
            'data_validade' => '2027-08-01',
            'qtde' => '0.0000',
            'unidade' => 'M2',
            'origem_tipo' => EstoqueLote::ORIGEM_VIRADA,
        ]);

        $lotesComQtde = $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->getJson('/api/v1/estoque/lotes?com_qtde=1')
            ->assertOk()
            ->json('data');
        $this->assertNotContains('VOL-ZERO', collect($lotesComQtde)->pluck('codigo')->all());

        $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->getJson('/api/v1/estoque/lotes?produto_id='.$zerado->id.'&com_qtde=1')
            ->assertOk()
            ->assertJsonCount(0, 'data');
    }

    public function test_movimento_item_carrega_lote_id(): void
    {
        $produto = $this->criarProduto('MP-FLM-001', 'MP', 'MP-FLM', true, true, 548);
        $aplicado = app(EstoqueSaldoWriter::class)->aplicarEntrada(
            $this->empresa,
            $produto,
            '2.0000',
            '20.00',
            [
                'codigo' => 'BOPP-A',
                'data_entrada' => '2026-06-01',
                'data_validade' => '2027-12-01',
            ]
        );
        $this->assertNotNull($aplicado['lote_id']);
        $this->assertTrue(
            EstoqueLote::query()->where('id', $aplicado['lote_id'])->exists()
        );
        $this->assertSame(0, EstoqueMovimentoItem::query()->count());
    }

    public function test_sku_sem_volume_marca_local_nomeado_sem_movimento(): void
    {
        Sanctum::actingAs($this->operador);
        $produto = $this->criarProduto('EMB-TUB-LOC', 'EMB', 'EMB-TUB', false, false);
        $headers = ['X-Empresa-Id' => (string) $this->empresa->id];

        $this->withHeaders($headers)
            ->postJson('/api/v1/estoque/saldos/'.$produto->id.'/local', ['nome' => 'Garagem'])
            ->assertStatus(422);

        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $produto->id,
            'qtde' => '12.0000',
            'unidade' => 'UN',
            'custo_medio' => '0',
        ]);

        $res = $this->withHeaders($headers)->postJson('/api/v1/estoque/saldos/'.$produto->id.'/local', [
            'nome' => 'Garagem',
        ]);
        $res->assertOk();
        $res->assertJsonPath('data.local.nome', 'Garagem');
        $this->assertNotNull($res->json('data.local.codigo'));
        $this->assertSame('12.0000', (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde'));
        $this->assertSame(0, \App\Models\EstoqueMovimento::query()->count());

        $deNovo = $this->withHeaders($headers)->postJson('/api/v1/estoque/saldos/'.$produto->id.'/local', [
            'nome' => 'garagem',
        ]);
        $deNovo->assertOk();
        $this->assertSame($res->json('data.local.id'), $deNovo->json('data.local.id'));

        $caixa = $this->criarProduto('EMB-CX-MAPA', 'EMB', 'EMB-CX', false, false);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $caixa->id,
            'qtde' => '8.0000',
            'unidade' => 'UN',
            'custo_medio' => '2.500000',
        ]);
        $antes = $this->withHeaders($headers)->getJson('/api/v1/estoque/mapa');
        $antes->assertOk();
        $this->assertNotNull(collect($antes->json('data.sem_local'))->firstWhere('codigo', 'EMB-CX-MAPA'));

        $this->withHeaders($headers)->postJson('/api/v1/estoque/saldos/'.$caixa->id.'/local', [
            'nome' => 'Caixas',
        ])->assertOk();

        $depois = $this->withHeaders($headers)->getJson('/api/v1/estoque/mapa');
        $depois->assertOk();
        $this->assertNull(collect($depois->json('data.sem_local'))->firstWhere('codigo', 'EMB-CX-MAPA'));
        $cell = collect($depois->json('data.locais'))->first(
            fn ($c) => collect($c['itens'] ?? [])->contains(fn ($i) => ($i['codigo'] ?? '') === 'EMB-CX-MAPA')
        );
        $this->assertNotNull($cell);
        $this->assertSame('8.0000', collect($cell['itens'])->firstWhere('codigo', 'EMB-CX-MAPA')['qtde']);

        $papel = $this->criarProduto('MP-PAP-LOC', 'MP', 'MP-PAP', true, false);
        $this->withHeaders($headers)
            ->postJson('/api/v1/estoque/saldos/'.$papel->id.'/local', ['nome' => 'Garagem'])
            ->assertStatus(422);
    }

    private ?int $ocId = null;

    private function criarProduto(
        string $codigo,
        string $familia,
        string $grupo,
        bool $lote,
        bool $validade,
        ?int $prazo = null
    ): Produto {
        return Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => $codigo,
            'familia' => $familia,
            'grupo' => $grupo,
            'descricao_fiscal' => $codigo,
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'custo_medio' => '0',
            'situacao' => 'ATIVO',
            'controla_lote' => $lote,
            'controla_validade' => $validade,
            'prazo_validade_dias' => $prazo,
        ]);
    }

    private function abrirOc(Produto $produto, string $qtde, string $valor): int
    {
        $res = $this->withHeaders(['X-Empresa-Id' => (string) $this->empresa->id])
            ->postJson('/api/v1/ordens-compra', [
                'fornecedor_id' => $this->fornecedor->id,
                'itens' => [
                    [
                        'produto_id' => $produto->id,
                        'qtde_pedida' => $qtde,
                        'valor_unitario' => $valor,
                    ],
                ],
            ])
            ->assertCreated();

        $this->ocId = (int) $res->json('data.id');
        $this->enviarOrdemCompra(['X-Empresa-Id' => (string) $this->empresa->id], $this->ocId);

        return (int) $res->json('data.itens.0.id');
    }

    private function ultimaOcId(): int
    {
        return (int) $this->ocId;
    }
}
