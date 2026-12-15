<?php

namespace Tests\Feature;

use App\Models\Cobranca;
use App\Models\Empresa;
use App\Models\EmpresaContaFinanceira;
use App\Models\NaturezaGerencial;
use App\Models\Orcamento;
use App\Models\OrcamentoLinkAprovacao;
use App\Models\ParametroEmpresa;
use App\Models\Parceiro;
use App\Models\ParceiroContato;
use App\Models\Titulo;
use App\Models\User;
use App\Services\Cadastros\NaturezaGerencialService;
use App\Services\Financeiro\AdiantamentoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Aceite + adiantamento PIX (estudo 32 §5.1 / ADR_ORC_ADIANTAMENTO_PIX).
 */
class AdiantamentoOrcamentoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $comercial;

    private User $financeiro;

    private Parceiro $parceiro;

    private EmpresaContaFinanceira $cfin;

    protected function setUp(): void
    {
        parent::setUp();

        foreach ([
            'orcamento.ler',
            'orcamento.escrever',
            'financeiro.ler',
            'financeiro.escrever',
        ] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        app(NaturezaGerencialService::class)->seedCatalog();
        $this->assertNotNull(NaturezaGerencial::query()->where('codigo', '1.01.01')->first());

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-ADI1',
            'razao_social' => 'RLP Adiantamento',
            'nome_fantasia' => 'RLP ADI',
            'cnpj' => '00000000000191',
            'situacao' => 'ATIVA',
        ]);

        $this->cfin = EmpresaContaFinanceira::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'CFIN-00001',
            'tipo' => EmpresaContaFinanceira::TIPO_BANCO,
            'descricao' => 'Conta PIX teste',
            'banco_codigo' => '077',
            'banco_nome' => 'Inter',
            'principal' => true,
            'ativa' => true,
            'ordem' => 0,
        ]);

        $this->parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-ADI01',
            'razao_social' => 'CLIENTE NOVO LIMITE ZERO',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
            'limite_credito' => '0.00',
            'whatsapp' => '31988887777',
            'contato_nome' => 'Ana Nova',
        ]);
        $this->completarParceiroParaProposta($this->parceiro);

        ParceiroContato::query()->create([
            'parceiro_id' => $this->parceiro->id,
            'nome' => 'Ana Nova',
            'whatsapp' => '31988887777',
            'principal' => true,
            'autorizado_aprovar' => true,
            'ordem' => 0,
        ]);

        $this->comercial = User::query()->create([
            'codigo' => 'USR-ADI1',
            'name' => 'Comercial ADI',
            'email' => 'comercial.adi@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->comercial->givePermissionTo(['orcamento.ler', 'orcamento.escrever']);
        $this->comercial->empresas()->attach($this->empresa->id);

        $this->financeiro = User::query()->create([
            'codigo' => 'USR-ADI2',
            'name' => 'Financeiro ADI',
            'email' => 'fin.adi@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->financeiro->givePermissionTo(['financeiro.ler', 'financeiro.escrever']);
        $this->financeiro->empresas()->attach($this->empresa->id);
    }

    /** @return array<string, mixed> */
    private function payload(): array
    {
        $fx = json_decode(
            (string) file_get_contents(dirname(__DIR__).'/fixtures/orcamento_brahva.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        return [
            'parceiro_id' => $this->parceiro->id,
            'medida' => $fx['medida'],
            'largura_cm' => $fx['largura_cm'],
            'puxada_cm' => $fx['puxada_cm'],
            'cores' => $fx['cores'],
            'papel' => $fx['papel'],
            'acabamento' => $fx['acabamento'],
            'modelos' => $fx['modelos'],
            'colunas' => $fx['colunas'],
            'etiq_por_rolo' => $fx['etiq_por_rolo'],
            'tubete' => $fx['tubete'],
            'z' => $fx['z'],
            'maquina' => $fx['maquina'],
            'maquina_roda_servico' => $fx['maquina_roda_servico'],
            'imposto_pct' => $fx['imposto_pct'],
            'matriz' => $fx['matriz'],
            'coluna_rebobinacao' => $fx['coluna_rebobinacao'],
            'tipo_troca_produto' => $fx['tipo_troca_produto'],
            'rpm' => $fx['rpm'],
            'overrides' => $fx['overrides'],
            'faixas' => array_map(static fn (array $f) => [
                'quantidade' => $f['quantidade'],
                'comissao_pct' => $f['comissao_pct'],
            ], $fx['faixas']),
            'prazo_entrega_dias' => 12,
            'validade_dias' => 7,
            'tolerancia_qtd_pct' => 20,
            // NOVO só gera PIX no aceite se a condição declarar sinal (ADR emenda 2026-12-15).
            'condicao_pagamento' => '50% sinal + 50% 28 DDL',
            'forma_pagamento' => 'PIX',
            'saida_etiqueta' => 'PE',
            'formato_faca' => 'DESENHADA',
            'facas' => [[
                'principal' => true,
                'formato' => 'DESENHADA',
                'medida' => $fx['medida'],
                'faca_nova' => false,
            ]],
        ];
    }

    private function criarEEnviar(): string
    {
        Sanctum::actingAs($this->comercial);
        $create = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/orcamentos', $this->payload());
        $create->assertCreated();
        $id = (int) $create->json('data.id');

        $contatoId = ParceiroContato::query()->where('parceiro_id', $this->parceiro->id)->value('id');
        $env = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
                'parceiro_contato_id' => $contatoId,
            ]);
        $env->assertOk();

        return (string) $env->json('data.token');
    }

    public function test_aprovacao_primeiro_pedido_emite_pix_e_aguarda_adiantamento(): void
    {
        $token = $this->criarEEnviar();

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('APROVADO', $ok->json('data.status'));
        $this->assertSame('AGUARDA_ADIANTAMENTO', $ok->json('data.financeiro_status'));
        $this->assertNotEmpty($ok->json('data.adiantamento.pix_copia_cola'));
        $this->assertGreaterThan(0, (float) $ok->json('data.adiantamento.valor'));

        $orc = Orcamento::query()->where('codigo', $ok->json('data.codigo'))->firstOrFail();
        $this->assertSame('AGUARDA_ADIANTAMENTO', $orc->financeiro_status);
        $this->assertNotNull($orc->adiantamento_titulo_id);

        $tit = Titulo::query()->findOrFail($orc->adiantamento_titulo_id);
        $this->assertSame(Titulo::TIPO_RECEBER, $tit->tipo);
        $this->assertSame('ADIANTAMENTO', $tit->origem);

        $cob = Cobranca::query()->where('titulo_id', $tit->id)->firstOrFail();
        $this->assertSame('mock', $cob->provider);
        $this->assertNotEmpty($cob->pix_copia_cola);

        // GET público pós-aceite = modo pagamento
        $show = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $show->assertOk();
        $this->assertSame('pagamento', $show->json('data.modo'));
        $this->assertNotEmpty($show->json('data.adiantamento.pix_copia_cola'));

        // Contas a receber lista o TIT
        Sanctum::actingAs($this->financeiro);
        $list = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/titulos?tipo=RECEBER');
        $list->assertOk();
        $this->assertTrue(collect($list->json('data'))->contains(fn ($r) => $r['codigo'] === $tit->codigo));
    }

    public function test_percentual_do_sinal_vem_da_condicao_nao_do_parametro_emp(): void
    {
        ParametroEmpresa::query()->create([
            'empresa_id' => $this->empresa->id,
            'chave' => AdiantamentoService::PARAM_PERCENTUAL,
            'valor' => '50',
            'status' => 'APROVADO',
            'versao' => 1,
        ]);

        Sanctum::actingAs($this->comercial);
        $create = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/orcamentos', array_merge($this->payload(), [
                'condicao_pagamento' => '30% sinal + 70% 28 DDL',
            ]));
        $create->assertCreated();
        $id = (int) $create->json('data.id');
        $orc = Orcamento::query()->findOrFail($id);
        $faixa0 = (float) \App\Support\OrcamentoAceiteFaixas::valorBaseAdiantamento($orc, 0);
        $this->assertGreaterThan(0, $faixa0);

        $contatoId = ParceiroContato::query()->where('parceiro_id', $this->parceiro->id)->value('id');
        $env = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
                'parceiro_contato_id' => $contatoId,
            ]);
        $env->assertOk();
        $token = (string) $env->json('data.token');

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('30', $ok->json('data.adiantamento.percentual'));
        $esperado = round($faixa0 * 0.30, 2);
        $this->assertEqualsWithDelta($esperado, (float) $ok->json('data.adiantamento.valor'), 0.02);
    }

    public function test_webhook_mock_baixa_idempotente_e_libera_orcamento(): void
    {
        $token = $this->criarEEnviar();
        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();

        $orc = Orcamento::query()->where('codigo', $ok->json('data.codigo'))->firstOrFail();
        $cob = Cobranca::query()->where('titulo_id', $orc->adiantamento_titulo_id)->firstOrFail();
        $tit = Titulo::query()->findOrFail($orc->adiantamento_titulo_id);

        $payload = [
            'event_id' => 'evt-1',
            'provider_ref' => $cob->provider_ref,
            'txid' => $cob->txid,
            'status' => 'PAGA',
            'valor' => (string) $tit->valor,
            'pago_em' => now()->toDateString(),
        ];

        $w1 = $this->postJson('/api/v1/webhooks/bancarios/mock', $payload);
        $w1->assertOk();
        $this->assertSame('PROCESSADO', $w1->json('data.resultado'));

        $orc->refresh();
        $tit->refresh();
        $this->assertSame(Titulo::STATUS_QUITADO, $tit->status);
        $this->assertSame('LIBERADO', $orc->financeiro_status);

        $w2 = $this->postJson('/api/v1/webhooks/bancarios/mock', $payload);
        $w2->assertOk();
        $this->assertSame('DUPLICADO', $w2->json('data.resultado'));
        $this->assertSame(1, $tit->baixas()->count());
    }

    public function test_aprovar_abre_cfin_se_a_empresa_nao_tiver(): void
    {
        $this->cfin->delete();
        $this->assertSame(0, EmpresaContaFinanceira::query()->where('empresa_id', $this->empresa->id)->count());

        $token = $this->criarEEnviar();
        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('AGUARDANDO_PAGAMENTO', $ok->json('data.status_exibicao'));
        $this->assertSame(1, EmpresaContaFinanceira::query()->where('empresa_id', $this->empresa->id)->where('ativa', true)->count());
    }

    public function test_simular_pagamento_pix_baixa_e_libera(): void
    {
        $token = $this->criarEEnviar();
        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('AGUARDANDO_PAGAMENTO', $ok->json('data.status_exibicao'));

        $sim = $this->postJson("/api/v1/publico/orcamentos/{$token}/simular-pagamento-pix");
        $sim->assertOk();
        $this->assertTrue($sim->json('data.ok'));
        $this->assertSame('APROVADO', $sim->json('data.status_exibicao'));
        $this->assertTrue($sim->json('data.adiantamento.pago'));

        $orc = Orcamento::query()->where('codigo', $ok->json('data.codigo'))->firstOrFail();
        $this->assertSame('LIBERADO', $orc->financeiro_status);
        $tit = Titulo::query()->findOrFail($orc->adiantamento_titulo_id);
        $this->assertSame(Titulo::STATUS_QUITADO, $tit->status);
        $this->assertSame(1, $tit->baixas()->count());
    }

    public function test_cliente_novo_com_limite_alto_ainda_exige_sinal_quando_condicao_declara(): void
    {
        $this->parceiro->update(['limite_credito' => '50000.00']);
        $token = $this->criarEEnviar();

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('AGUARDA_ADIANTAMENTO', $ok->json('data.financeiro_status'));
        $this->assertNotNull($ok->json('data.adiantamento'));
    }

    public function test_cliente_novo_com_14_ddl_nao_inventa_entrada_de_50(): void
    {
        Sanctum::actingAs($this->comercial);
        $create = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/orcamentos', array_merge($this->payload(), [
                'condicao_pagamento' => '14 DDL',
            ]));
        $create->assertCreated();
        $id = (int) $create->json('data.id');

        $contatoId = ParceiroContato::query()->where('parceiro_id', $this->parceiro->id)->value('id');
        $env = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
                'parceiro_contato_id' => $contatoId,
            ]);
        $env->assertOk();
        $token = (string) $env->json('data.token');

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('APROVADO', $ok->json('data.status'));
        $this->assertSame('LIBERADO', $ok->json('data.financeiro_status'));
        $this->assertNull($ok->json('data.adiantamento'));
        $this->assertSame(0, Titulo::query()->where('origem', 'ADIANTAMENTO')->count());
    }

    public function test_pendente_com_14_ddl_ainda_exige_sinal(): void
    {
        $this->seedHistoricoPedido();
        $this->seedTituloReceberVencido();

        Sanctum::actingAs($this->comercial);
        $create = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/orcamentos', array_merge($this->payload(), [
                'condicao_pagamento' => '14 DDL',
            ]));
        $create->assertCreated();
        $id = (int) $create->json('data.id');
        $contatoId = ParceiroContato::query()->where('parceiro_id', $this->parceiro->id)->value('id');
        $env = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
                'parceiro_contato_id' => $contatoId,
            ]);
        $env->assertOk();
        $token = (string) $env->json('data.token');

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('AGUARDA_ADIANTAMENTO', $ok->json('data.financeiro_status'));
        $this->assertSame('50', $ok->json('data.adiantamento.percentual'));
    }

    public function test_recorrente_limpo_nao_exige_sinal_mesmo_com_limite_zero(): void
    {
        $this->seedHistoricoPedido();
        $this->parceiro->update(['limite_credito' => '0.00']);
        $token = $this->criarEEnviar();

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('APROVADO', $ok->json('data.status'));
        $this->assertSame('LIBERADO', $ok->json('data.financeiro_status'));
        $this->assertNull($ok->json('data.adiantamento'));
        $this->assertSame(0, Titulo::query()->where('origem', 'ADIANTAMENTO')->count());
    }

    public function test_recorrente_com_titulo_vencido_exige_sinal(): void
    {
        $this->seedHistoricoPedido();
        $this->parceiro->update(['limite_credito' => '50000.00']);
        $this->seedTituloReceberVencido();

        $token = $this->criarEEnviar();
        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('AGUARDA_ADIANTAMENTO', $ok->json('data.financeiro_status'));
        $this->assertNotNull($ok->json('data.adiantamento'));
    }

    public function test_emp_obrigatorio_forca_sinal_em_recorrente_limpo_mesmo_com_so_ddl(): void
    {
        $this->seedHistoricoPedido();
        $this->parceiro->update(['limite_credito' => '50000.00']);
        ParametroEmpresa::query()->create([
            'empresa_id' => $this->empresa->id,
            'chave' => AdiantamentoService::PARAM_OBRIGATORIO,
            'valor' => 'SIM',
            'status' => 'APROVADO',
            'versao' => 1,
        ]);

        Sanctum::actingAs($this->comercial);
        $create = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/orcamentos', array_merge($this->payload(), [
                'condicao_pagamento' => '14 DDL',
            ]));
        $create->assertCreated();
        $id = (int) $create->json('data.id');
        $contatoId = ParceiroContato::query()->where('parceiro_id', $this->parceiro->id)->value('id');
        $env = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
                'parceiro_contato_id' => $contatoId,
            ]);
        $env->assertOk();
        $token = (string) $env->json('data.token');

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ]);
        $ok->assertOk();
        $this->assertSame('AGUARDA_ADIANTAMENTO', $ok->json('data.financeiro_status'));
        $this->assertSame('50', $ok->json('data.adiantamento.percentual'));
    }

    public function test_parceiro_show_inclui_politica_comercial(): void
    {
        Sanctum::actingAs($this->comercial);
        $show = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/parceiros/'.$this->parceiro->id);
        $show->assertOk();
        $this->assertSame('NOVO', $show->json('data.politica_comercial.perfil'));
        $this->assertTrue($show->json('data.politica_comercial.exige_sinal'));
        $this->assertSame('CLIENTE_NOVO', $show->json('data.politica_comercial.motivo'));

        $this->seedHistoricoPedido();
        $show2 = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/parceiros/'.$this->parceiro->id);
        $show2->assertOk();
        $this->assertSame('RECORRENTE_LIMPO', $show2->json('data.politica_comercial.perfil'));
        $this->assertFalse($show2->json('data.politica_comercial.exige_sinal'));
    }

    public function test_throttle_adiantamento_nao_bloqueia_show(): void
    {
        Cache::flush();
        $token = $this->criarEEnviar();
        $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ])->assertOk();

        $path = "/api/v1/publico/orcamentos/{$token}/adiantamento";
        for ($i = 0; $i < 30; $i++) {
            $this->getJson($path)->assertOk();
        }
        $limited = $this->getJson($path);
        $limited->assertStatus(429);
        $this->assertSame('RATE_LIMIT', $limited->json('code'));
        $this->assertStringContainsString('Aguarde', (string) $limited->json('message'));

        $this->getJson("/api/v1/publico/orcamentos/{$token}")->assertOk();
        Cache::flush();
    }

    public function test_throttle_publico_isola_por_ip_forwarded(): void
    {
        Cache::flush();
        $token = $this->criarEEnviar();
        $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Ana Nova',
        ])->assertOk();

        $path = "/api/v1/publico/orcamentos/{$token}/adiantamento";
        $proxy = ['REMOTE_ADDR' => '172.18.0.10'];

        for ($i = 0; $i < 30; $i++) {
            $this->withServerVariables($proxy)
                ->withHeader('X-Forwarded-For', '203.0.113.10')
                ->getJson($path)
                ->assertOk();
        }
        $this->withServerVariables($proxy)
            ->withHeader('X-Forwarded-For', '203.0.113.10')
            ->getJson($path)
            ->assertStatus(429);

        $this->withServerVariables($proxy)
            ->withHeader('X-Forwarded-For', '203.0.113.20')
            ->getJson($path)
            ->assertOk();

        Cache::flush();
    }

    private function seedHistoricoPedido(): void
    {
        $this->seedParceiroRecorrenteLimpo($this->empresa, $this->parceiro, 9001);
    }

    private function seedTituloReceberVencido(): void
    {
        $natureza = NaturezaGerencial::query()->where('codigo', '1.01.01')->firstOrFail();
        Titulo::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'TIT-VENC-00001',
            'tipo' => Titulo::TIPO_RECEBER,
            'parceiro_id' => $this->parceiro->id,
            'natureza_id' => $natureza->id,
            'origem' => Titulo::ORIGEM_AVULSO,
            'documento' => 'PENDENCIA',
            'parcela' => 1,
            'n_dup' => 1,
            'emissao' => now()->subDays(40)->toDateString(),
            'vencimento' => now()->subDays(10)->toDateString(),
            'valor' => '100.00',
            'saldo' => '100.00',
            'status' => Titulo::STATUS_ABERTO,
        ]);
    }
}
