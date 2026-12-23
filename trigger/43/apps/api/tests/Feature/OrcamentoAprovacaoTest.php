<?php

namespace Tests\Feature;

use App\Mail\OrcamentoPropostaMail;
use App\Models\Empresa;
use App\Models\Orcamento;
use App\Models\OrcamentoItem;
use App\Models\OrcamentoLinkAprovacao;
use App\Models\Parceiro;
use App\Models\ParceiroContato;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OrcamentoAprovacaoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $comercial;

    private Parceiro $parceiro;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('orcamento.ler', 'web');
        Permission::findOrCreate('orcamento.escrever', 'web');

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-APV1',
            'razao_social' => 'RLP Teste Aprovacao',
            'nome_fantasia' => 'RLP',
            'cnpj' => '00000000000191',
            'situacao' => 'ATIVA',
            'email' => 'comercial@rlp.test',
            'telefone' => '3133334444',
            'municipio' => 'Betim',
            'uf' => 'MG',
        ]);

        $this->parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-00001',
            'razao_social' => 'CLIENTE APV',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
            'whatsapp' => '31999998888',
            'contato_nome' => 'Maria Compradora',
            // Recorrente limpo → sem sinal no aceite (política histórico). PIX = AdiantamentoOrcamentoTest.
            'limite_credito' => '10000.00',
        ]);
        $this->completarParceiroParaProposta($this->parceiro);

        $this->seedParceiroRecorrenteLimpo($this->empresa, $this->parceiro);

        ParceiroContato::query()->create([
            'parceiro_id' => $this->parceiro->id,
            'nome' => 'Maria Compradora',
            'funcao' => 'Compras',
            'whatsapp' => '31999998888',
            'email' => 'maria@cliente.test',
            'principal' => true,
            'autorizado_aprovar' => true,
            'ordem' => 0,
        ]);

        ParceiroContato::query()->create([
            'parceiro_id' => $this->parceiro->id,
            'nome' => 'João Financeiro',
            'funcao' => 'Financeiro',
            'email' => 'joao@cliente.test',
            'principal' => false,
            'autorizado_aprovar' => false,
            'ordem' => 1,
        ]);

        $this->comercial = User::query()->create([
            'codigo' => 'USR-APV1',
            'name' => 'Comercial APV',
            'email' => 'comercial.apv@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->comercial->givePermissionTo(['orcamento.ler', 'orcamento.escrever']);
        $this->comercial->empresas()->attach($this->empresa->id);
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
            'condicao_pagamento' => '28 DDL',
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

    private function criarOrcamento(): int
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        return (int) $this->withHeaders($h)
            ->postJson('/api/v1/orcamentos', $this->payload())
            ->json('data.id');
    }

    public function test_enviar_gera_link_e_trava_edicao(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $dest = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/destinatarios-aprovacao");
        $dest->assertOk();
        $this->assertTrue($dest->json('data.parceiro_pronto.apto'));
        $this->assertSame([], $dest->json('data.parceiro_pronto.pendencias'));
        $this->assertFalse($dest->json('data.parceiro_fiscal.apto_cadastro'));
        $this->assertNotEmpty($dest->json('data.parceiro_fiscal.pendencias'));
        $this->assertTrue($dest->json('data.orcamento_pronto.apto'));
        $this->assertSame([], $dest->json('data.orcamento_pronto.pendencias'));
        $this->assertCount(1, $dest->json('data.destinatarios'));
        $this->assertSame('Maria Compradora', $dest->json('data.destinatarios.0.nome'));
        $contatoId = $dest->json('data.destinatarios.0.parceiro_contato_id');

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
            'parceiro_contato_id' => $contatoId,
        ]);
        $env->assertOk();
        $this->assertSame('ENVIADO', $env->json('data.orcamento.status'));
        $this->assertFalse($env->json('data.orcamento.editavel'));
        $this->assertSame('Maria Compradora', $env->json('data.destinatario.nome'));
        $this->assertStringContainsString('Maria', $env->json('data.mensagem'));
        $url = $env->json('data.url');
        $this->assertStringContainsString('/p/', $url);
        $this->assertStringContainsString($env->json('data.token'), $env->json('data.mensagem'));
        $this->assertStringContainsString('wa.me/', (string) $env->json('data.canal_url'));
        $this->assertStringContainsString('não compartilhe', $env->json('data.mensagem'));
        $this->assertStringContainsString('aprovar ou recusar', $env->json('data.mensagem'));
        $this->assertStringContainsString('Acesse a proposta:', $env->json('data.mensagem'));

        $upd = $this->withHeaders($h)->putJson("/api/v1/orcamentos/{$id}", $this->payload());
        $upd->assertStatus(422);

        $del = $this->withHeaders($h)->deleteJson("/api/v1/orcamentos/{$id}");
        $del->assertStatus(422);
    }

    public function test_fichas_destacam_contato_responsavel_e_travam_no_envio(): void
    {
        Sanctum::actingAs($this->comercial);
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $show = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}");
        $show->assertOk();
        $this->assertSame('Maria Compradora', $show->json('data.contato_cliente.nome'));
        $this->assertSame('Compras', $show->json('data.contato_cliente.funcao'));
        $this->assertArrayNotHasKey('email', $show->json('data.contato_cliente'));
        $this->assertArrayNotHasKey('whatsapp', $show->json('data.contato_cliente'));

        $prev = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $prev->assertOk();
        $this->assertSame('Maria Compradora', $prev->json('data.destinatario.nome'));
        $this->assertSame('Compras', $prev->json('data.destinatario.funcao'));
        $this->assertArrayNotHasKey('email', $prev->json('data.destinatario'));
        $this->assertArrayNotHasKey('destino', $prev->json('data.destinatario'));

        $ana = ParceiroContato::query()->create([
            'parceiro_id' => $this->parceiro->id,
            'nome' => 'Ana Diretora',
            'funcao' => 'Diretora',
            'whatsapp' => '31988887777',
            'principal' => false,
            'autorizado_aprovar' => true,
            'ordem' => 2,
        ]);

        $antes = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $this->assertSame('Maria Compradora', $antes->json('data.destinatario.nome'));

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
            'parceiro_contato_id' => $ana->id,
        ]);
        $env->assertOk();
        $token = $env->json('data.token');

        $ana->update(['nome' => 'Ana Alterada', 'funcao' => 'Outra']);

        $showDepois = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}");
        $this->assertSame('Ana Diretora', $showDepois->json('data.contato_cliente.nome'));
        $this->assertSame('Diretora', $showDepois->json('data.contato_cliente.funcao'));

        $prevDepois = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $this->assertSame('Ana Diretora', $prevDepois->json('data.destinatario.nome'));
        $this->assertSame('Diretora', $prevDepois->json('data.destinatario.funcao'));

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertSame('Ana Diretora', $pub->json('data.destinatario.nome'));
        $this->assertSame('Diretora', $pub->json('data.destinatario.funcao'));
        $this->assertArrayNotHasKey('email', $pub->json('data.destinatario'));
    }

    public function test_ficha_sem_pessoa_no_cadastro_nao_repete_a_empresa(): void
    {
        ParceiroContato::query()->where('parceiro_id', $this->parceiro->id)->delete();
        $this->parceiro->update([
            'contato_nome' => null,
            'contato_funcao' => null,
        ]);

        Sanctum::actingAs($this->comercial);
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $show = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}");
        $show->assertOk();
        $this->assertNull($show->json('data.contato_cliente'));

        $prev = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $prev->assertOk();
        $this->assertNull($prev->json('data.destinatario.nome'));
        $this->assertNull($prev->json('data.destinatario.funcao'));
    }

    public function test_exige_destinatario_quando_ha_varios_autorizados(): void
    {
        ParceiroContato::query()->create([
            'parceiro_id' => $this->parceiro->id,
            'nome' => 'Ana Diretora',
            'funcao' => 'Diretora',
            'whatsapp' => '31988887777',
            'principal' => false,
            'autorizado_aprovar' => true,
            'ordem' => 2,
        ]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $fail = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", []);
        $fail->assertStatus(422);

        $lista = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/destinatarios-aprovacao");
        $this->assertCount(2, $lista->json('data.destinatarios'));
        $cid = $lista->json('data.destinatarios.1.parceiro_contato_id');

        $ok = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao", [
            'parceiro_contato_id' => $cid,
        ]);
        $ok->assertOk();
        $this->assertSame('Ana Diretora', $ok->json('data.destinatario.nome'));
    }

    public function test_cliente_aprova_pelo_link_e_link_some(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertSame('VISUALIZADO', $pub->json('data.status'));
        $this->assertNull($pub->json('data.aceite'));
        $this->assertSame('Maria Compradora', $pub->json('data.destinatario.nome'));
        $this->assertStringContainsString('Maria Compradora', $pub->json('data.destinatario.instrucao'));
        $this->assertArrayNotHasKey('imposto', $pub->json('data'));
        $this->assertArrayHasKey('faixas', $pub->json('data'));
        // DTO comercial não vaza composição de custo
        $this->assertArrayNotHasKey('valor_papel', $pub->json('data.faixas.0'));
        $this->assertSame('RETIRAR', $pub->json('data.frete.modo'));
        $this->assertSame('Retirada no local', $pub->json('data.frete.texto'));
        $this->assertFalse($pub->json('data.frete.somavel'));
        $this->assertEqualsWithDelta(
            (float) $pub->json('data.faixas.0.valor_etiqueta') + (float) $pub->json('data.faixas.0.valor_matriz'),
            (float) $pub->json('data.faixas.0.valor_total'),
            0.02,
        );

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Maria Compradora',
        ]);
        $ok->assertOk();
        $this->assertSame('APROVADO', $ok->json('data.status'));

        $orc = Orcamento::query()->findOrFail($id);
        $this->assertSame('APROVADO', $orc->status);
        $this->assertSame(0, $orc->aceite_faixa_index);
        $this->assertSame('Maria Compradora', $orc->aceite_nome_cliente);

        $gone = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $gone->assertOk();
        $this->assertSame('complemento', $gone->json('data.modo'));
        $this->assertTrue($gone->json('data.complemento_fiscal.precisa'));
        $this->assertArrayNotHasKey('faixas', $gone->json('data'));

        $ficha = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $ficha->assertOk();
        $this->assertSame('APROVADO', $ficha->json('data.status'));
        $this->assertSame('Maria Compradora', $ficha->json('data.aceite.nome'));
        $this->assertSame('Compras', $ficha->json('data.aceite.funcao'));
        $this->assertNotEmpty($ficha->json('data.aceite.decidido_em'));
        $this->assertSame(0, $ficha->json('data.aceite.faixa_index'));
        $this->assertSame(0, $ficha->json('data.aceite.itens.0.faixa_index'));
        $this->assertSame(
            (int) $ficha->json('data.faixas.0.quantidade'),
            (int) $ficha->json('data.aceite.itens.0.quantidade'),
        );
        $this->assertEqualsWithDelta(
            (float) $ficha->json('data.faixas.0.valor_total'),
            (float) $ficha->json('data.aceite.itens.0.valor_total'),
            0.02,
        );
        $this->assertArrayNotHasKey('aceite_ip', $ficha->json('data.aceite'));
        $this->assertArrayNotHasKey('aceite_user_agent', $ficha->json('data.aceite'));
        $this->assertArrayNotHasKey('valor_gordura', $ficha->json('data'));
        $this->assertArrayNotHasKey('valor_gordura', $ficha->json('data.aceite'));
    }

    public function test_recusa_permite_editar_e_reenviar(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'RECUSAR',
            'motivo' => 'Preço alto',
        ])->assertOk();

        $ficha = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $ficha->assertOk();
        $this->assertSame('REPROVADO', $ficha->json('data.status'));
        $this->assertSame('Preço alto', $ficha->json('data.aceite.motivo'));
        $this->assertNull($ficha->json('data.aceite.nome'));
        $this->assertNull($ficha->json('data.aceite.funcao'));
        $this->assertNull($ficha->json('data.aceite.faixa_index'));
        $this->assertSame([], $ficha->json('data.aceite.itens'));

        $this->getJson("/api/v1/publico/orcamentos/{$token}")->assertStatus(410);

        $show = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}");
        $show->assertOk();
        $this->assertSame('REPROVADO', $show->json('data.status'));
        $this->assertTrue($show->json('data.editavel'));

        $payload = $this->payload();
        $payload['modelos'] = 4;
        $upd = $this->withHeaders($h)->putJson("/api/v1/orcamentos/{$id}", $payload);
        $upd->assertOk();
        $this->assertSame('CALCULADO', $upd->json('data.status'));
        $this->assertSame(2, $upd->json('data.versao'));

        $linkAntigo = OrcamentoLinkAprovacao::query()->where('orcamento_id', $id)->first();
        $this->assertFalse((bool) $linkAntigo?->ativo);

        $env2 = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env2->assertOk();
        $token2 = $env2->json('data.token');
        $this->assertNotSame($token, $token2);
        $this->getJson("/api/v1/publico/orcamentos/{$token2}")->assertOk();
    }

    public function test_lembrete_reusa_mesmo_token(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $t1 = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")->json('data.token');
        $t2 = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $t2->assertOk();
        $this->assertTrue($t2->json('data.reutilizado'));
        $this->assertSame($t1, $t2->json('data.token'));
    }

    public function test_proposta_publica_expoe_composicao_dos_modelos(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $payload = $this->payload();
        $payload['modelos'] = 2;
        $payload['modelos_composicao'] = [
            ['nome' => 'maçã verde', 'percentual' => 30, 'valor_arte' => 90, 'tintas' => ['Pantone 354', 'Preto']],
            ['nome' => 'abacate', 'percentual' => 70, 'valor_arte' => 10],
        ];

        $id = (int) $this->withHeaders($h)->postJson('/api/v1/orcamentos', $payload)->json('data.id');
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertSame(2, $pub->json('data.descricao.modelos'));
        $this->assertSame('maçã verde', $pub->json('data.descricao.modelos_composicao.0.nome'));
        $this->assertEqualsWithDelta(30.0, (float) $pub->json('data.descricao.modelos_composicao.0.percentual'), 0.01);
        $this->assertEqualsWithDelta(90.0, (float) $pub->json('data.descricao.modelos_composicao.0.valor_arte'), 0.01);
        $this->assertSame(['Pantone 354', 'Preto'], $pub->json('data.descricao.modelos_composicao.0.tintas'));
        $this->assertSame([], $pub->json('data.descricao.modelos_composicao.1.tintas'));
        $this->assertSame('abacate', $pub->json('data.descricao.modelos_composicao.1.nome'));
        $this->assertEqualsWithDelta(70.0, (float) $pub->json('data.descricao.modelos_composicao.1.percentual'), 0.01);
        $this->assertEqualsWithDelta(10.0, (float) $pub->json('data.descricao.modelos_composicao.1.valor_arte'), 0.01);
        $this->assertEqualsWithDelta(100.0, (float) $pub->json('data.faixas.0.valor_artes'), 0.01);
        // Continua sem vazar breakdown de custo
        $this->assertArrayNotHasKey('valor_papel', $pub->json('data.faixas.0'));
    }

    public function test_url_arte_persiste_e_aparece_na_proposta_publica(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $arte = 'https://drive.google.com/file/d/abc123/view';
        $payload = $this->payload();
        $payload['url_arte'] = $arte;

        $create = $this->withHeaders($h)->postJson('/api/v1/orcamentos', $payload);
        $create->assertCreated();
        $this->assertSame($arte, $create->json('data.input_snapshot.url_arte'));
        $id = (int) $create->json('data.id');

        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertSame($arte, $pub->json('data.url_arte'));

        $prev = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $prev->assertOk();
        $this->assertSame($arte, $prev->json('data.url_arte'));
    }

    public function test_url_arte_rejeita_esquema_inseguro(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $payload = $this->payload();
        $payload['url_arte'] = 'javascript:alert(1)';

        $this->withHeaders($h)
            ->postJson('/api/v1/orcamentos', $payload)
            ->assertStatus(422)
            ->assertJsonValidationErrors(['url_arte']);
    }

    public function test_cliente_escolhe_segunda_faixa_na_etiqueta(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertGreaterThanOrEqual(2, count($pub->json('data.faixas')));
        $this->assertSame(10000, (int) $pub->json('data.faixas.1.quantidade'));
        $this->assertArrayNotHasKey('itens', $pub->json('data'));

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 1,
            'nome_cliente' => 'Maria Compradora',
        ]);
        $ok->assertOk();
        $this->assertSame(1, Orcamento::query()->findOrFail($id)->aceite_faixa_index);
        $this->assertSame(
            1,
            OrcamentoItem::query()->where('orcamento_id', $id)->value('aceite_faixa_index')
        );
    }

    public function test_proposta_multi_item_etiqueta_expoe_faixas_e_aceita_indice(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $job = $this->payload();
        unset($job['parceiro_id']);
        $create = $this->withHeaders($h)->postJson('/api/v1/orcamentos', [
            'parceiro_id' => $this->parceiro->id,
            'tipo_operacao' => 'INDUSTRIALIZACAO',
            'prazo_entrega_dias' => 12,
            'validade_dias' => 7,
            'condicao_pagamento' => '28 DDL',
            'forma_pagamento' => 'PIX',
            'itens' => [
                array_merge($job, ['rotulo' => 'Frente', 'necessidade' => 'PRODUCAO']),
                array_merge($job, [
                    'rotulo' => 'Verso',
                    'necessidade' => 'PRODUCAO',
                    'medida' => '60X40',
                    'largura_cm' => 62,
                ]),
            ],
        ]);
        $create->assertCreated();
        $id = (int) $create->json('data.id');

        $env = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $token = $env->json('data.token');

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertCount(2, $pub->json('data.itens'));
        $this->assertGreaterThanOrEqual(2, count($pub->json('data.faixas')));
        $this->assertSame('PRODUCAO', $pub->json('data.descricao.necessidade'));
        $this->assertNull($pub->json('data.descricao.produto_codigo'));

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 1,
            'nome_cliente' => 'Maria Compradora',
        ]);
        $ok->assertOk();
        $this->assertSame(1, Orcamento::query()->findOrFail($id)->aceite_faixa_index);
        $idxs = OrcamentoItem::query()
            ->where('orcamento_id', $id)
            ->orderBy('ordem')
            ->pluck('aceite_faixa_index')
            ->all();
        $this->assertSame([1, 1], $idxs);
    }

    public function test_proposta_multi_item_aceita_faixa_por_posicao(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $job = $this->payload();
        unset($job['parceiro_id']);
        $create = $this->withHeaders($h)->postJson('/api/v1/orcamentos', [
            'parceiro_id' => $this->parceiro->id,
            'tipo_operacao' => 'INDUSTRIALIZACAO',
            'prazo_entrega_dias' => 12,
            'validade_dias' => 7,
            'condicao_pagamento' => '28 DDL',
            'forma_pagamento' => 'PIX',
            'itens' => [
                array_merge($job, ['rotulo' => 'Frente', 'necessidade' => 'PRODUCAO']),
                array_merge($job, [
                    'rotulo' => 'Verso',
                    'necessidade' => 'PRODUCAO',
                    'medida' => '60X40',
                    'largura_cm' => 62,
                ]),
            ],
        ]);
        $create->assertCreated();
        $id = (int) $create->json('data.id');

        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixas_itens' => [
                ['ordem' => 1, 'faixa_index' => 1],
                ['ordem' => 2, 'faixa_index' => 0],
            ],
            'nome_cliente' => 'Maria Compradora',
        ]);
        $ok->assertOk();

        $orc = Orcamento::query()->findOrFail($id);
        $this->assertSame(1, $orc->aceite_faixa_index);
        $idxs = OrcamentoItem::query()
            ->where('orcamento_id', $id)
            ->orderBy('ordem')
            ->pluck('aceite_faixa_index')
            ->all();
        $this->assertSame([1, 0], $idxs);

        $ficha = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $ficha->assertOk();
        $this->assertSame(1, $ficha->json('data.aceite.faixa_index'));
        $this->assertSame(1, $ficha->json('data.aceite.itens.0.faixa_index'));
        $this->assertSame(0, $ficha->json('data.aceite.itens.1.faixa_index'));
        $this->assertSame('Frente', $ficha->json('data.aceite.itens.0.rotulo'));
        $this->assertSame('Verso', $ficha->json('data.aceite.itens.1.rotulo'));
        $this->assertSame('Maria Compradora', $ficha->json('data.aceite.nome'));
        $this->assertSame('Compras', $ficha->json('data.aceite.funcao'));
        $this->assertSame(
            (int) $ficha->json('data.itens.0.faixas.1.quantidade'),
            (int) $ficha->json('data.aceite.itens.0.quantidade'),
        );
        $this->assertSame(
            (int) $ficha->json('data.itens.1.faixas.0.quantidade'),
            (int) $ficha->json('data.aceite.itens.1.quantidade'),
        );
        $this->assertArrayNotHasKey('aceite_ip', $ficha->json('data.aceite'));
    }

    public function test_proposta_multi_item_rejeita_mapa_incompleto(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $job = $this->payload();
        unset($job['parceiro_id']);
        $create = $this->withHeaders($h)->postJson('/api/v1/orcamentos', [
            'parceiro_id' => $this->parceiro->id,
            'tipo_operacao' => 'INDUSTRIALIZACAO',
            'prazo_entrega_dias' => 12,
            'validade_dias' => 7,
            'condicao_pagamento' => '28 DDL',
            'forma_pagamento' => 'PIX',
            'itens' => [
                array_merge($job, ['rotulo' => 'Frente', 'necessidade' => 'PRODUCAO']),
                array_merge($job, ['rotulo' => 'Verso', 'necessidade' => 'PRODUCAO']),
            ],
        ]);
        $create->assertCreated();
        $id = (int) $create->json('data.id');
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $fail = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixas_itens' => [
                ['ordem' => 1, 'faixa_index' => 0],
            ],
            'nome_cliente' => 'Maria Compradora',
        ]);
        $fail->assertStatus(422);
        $fail->assertJsonValidationErrors(['faixas_itens']);
    }

    public function test_previa_interna_sem_decidir_e_sem_consumir_link(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $id = $this->criarOrcamento();
        $prev = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $prev->assertOk();
        $this->assertSame('preview', $prev->json('data.modo'));
        $this->assertTrue($prev->json('data.somente_leitura'));
        $this->assertNull($prev->json('data.aceite'));
        $this->assertFalse($prev->json('data.disponivel'));
        $this->assertArrayHasKey('faixas', $prev->json('data'));
        $this->assertArrayHasKey('formato_faca', $prev->json('data.descricao'));
        $this->assertArrayHasKey('medida', $prev->json('data.descricao'));
        $this->assertArrayNotHasKey('z', $prev->json('data.descricao'));
        $this->assertArrayNotHasKey('maquina', $prev->json('data.descricao'));
        $this->assertArrayNotHasKey('valor_papel', $prev->json('data.faixas.0'));

        $this->assertSame('CLIENTE APV', $prev->json('data.cliente.razao_social'));
        $this->assertSame('60746948000112', $prev->json('data.cliente.cnpj_cpf'));
        $this->assertSame('Rua Teste Comercial', $prev->json('data.cliente.logradouro'));
        $this->assertSame('100', $prev->json('data.cliente.numero'));
        $this->assertSame('Betim', $prev->json('data.cliente.municipio'));
        $this->assertSame('MG', $prev->json('data.cliente.uf'));
        $this->assertSame('32600000', $prev->json('data.cliente.cep'));
        $this->assertSame('31999998888', $prev->json('data.cliente.whatsapp'));

        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        // Prévia não marca VISUALIZADO
        $this->assertSame('ENVIADO', Orcamento::query()->findOrFail($id)->status);

        $prev2 = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/proposta-comercial");
        $prev2->assertOk();
        $this->assertSame('preview', $prev2->json('data.modo'));
        $this->assertSame('ENVIADO', Orcamento::query()->findOrFail($id)->status);

        // Link do cliente continua decidível
        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertTrue($pub->json('data.disponivel'));
        $this->assertNotSame('preview', $pub->json('data.modo'));
    }

    public function test_enviar_dispara_email_ao_contato_mesmo_com_whatsapp_preferido(): void
    {
        Mail::fake();

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertTrue($env->json('data.email_enviado'));
        $this->assertSame('maria@cliente.test', $env->json('data.email_destino'));
        $this->assertNull($env->json('data.email_motivo'));
        // Canal preferido continua WhatsApp (clipboard / wa.me intactos).
        $this->assertStringContainsString('wa.me/', (string) $env->json('data.canal_url'));

        Mail::assertSent(OrcamentoPropostaMail::class, function (OrcamentoPropostaMail $mail) {
            return $mail->hasTo('maria@cliente.test')
                && $mail->hasReplyTo('comercial@rlp.test')
                && str_contains($mail->url, '/p/');
        });
    }

    public function test_enviar_sem_email_no_cadastro_nao_quebra_link(): void
    {
        Mail::fake();

        ParceiroContato::query()
            ->where('parceiro_id', $this->parceiro->id)
            ->where('autorizado_aprovar', true)
            ->update(['email' => null]);
        $this->parceiro->update(['email' => null]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertSame('ENVIADO', $env->json('data.orcamento.status'));
        $this->assertFalse($env->json('data.email_enviado'));
        $this->assertSame('sem_email_cadastro', $env->json('data.email_motivo'));
        $this->assertStringContainsString('/p/', $env->json('data.url'));

        Mail::assertNothingSent();
    }

    public function test_enviar_usa_email_do_parceiro_se_contato_sem_email(): void
    {
        Mail::fake();

        ParceiroContato::query()
            ->where('parceiro_id', $this->parceiro->id)
            ->where('autorizado_aprovar', true)
            ->update(['email' => null]);
        $this->parceiro->update(['email' => 'financeiro@parceiro.test']);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertTrue($env->json('data.email_enviado'));
        $this->assertSame('financeiro@parceiro.test', $env->json('data.email_destino'));
        Mail::assertSent(OrcamentoPropostaMail::class, fn (OrcamentoPropostaMail $m) => $m->hasTo('financeiro@parceiro.test'));
    }

    public function test_flag_orcamento_email_auto_desliga_envio(): void
    {
        Mail::fake();
        config(['erp.orcamento_email_auto' => false]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertFalse($env->json('data.email_enviado'));
        $this->assertSame('desligado', $env->json('data.email_motivo'));
        Mail::assertNothingSent();
    }

    public function test_enviar_dispara_whatsapp_via_viazap_mesmo_com_email_no_cadastro(): void
    {
        Mail::fake();
        Http::fake([
            '*/v1/messages' => Http::response(['id' => 'msg_1', 'status' => 'queued'], 202),
        ]);
        config([
            'erp.viazap.base_url' => 'https://viazap.test',
            'erp.viazap.token' => 'zpv_test_token',
            'erp.orcamento_whatsapp_auto' => true,
        ]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertTrue($env->json('data.zap_enviado'));
        $this->assertSame('5531999998888', $env->json('data.zap_destino'));
        $this->assertNull($env->json('data.zap_motivo'));
        $this->assertStringContainsString('wa.me/', (string) $env->json('data.canal_url'));

        Http::assertSent(function ($request) {
            $body = $request->data();
            $codigo = (string) Orcamento::query()->orderByDesc('id')->value('codigo');

            return str_contains($request->url(), '/v1/messages')
                && $request->hasHeader('Authorization', 'Bearer zpv_test_token')
                && str_starts_with((string) ($body['external_id'] ?? ''), $codigo.':')
                && ($body['to'] ?? '') === '5531999998888'
                && ($body['type'] ?? '') === 'text'
                && str_contains((string) ($body['body'] ?? ''), '/p/');
        });
    }

    public function test_enviar_sem_whatsapp_no_cadastro_nao_quebra_link(): void
    {
        Mail::fake();
        Http::fake();
        config([
            'erp.viazap.base_url' => 'https://viazap.test',
            'erp.viazap.token' => 'zpv_test_token',
            'erp.orcamento_whatsapp_auto' => true,
        ]);

        ParceiroContato::query()
            ->where('parceiro_id', $this->parceiro->id)
            ->where('autorizado_aprovar', true)
            ->update(['whatsapp' => null]);
        $this->parceiro->update(['whatsapp' => null]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertSame('ENVIADO', $env->json('data.orcamento.status'));
        $this->assertFalse($env->json('data.zap_enviado'));
        $this->assertSame('sem_whatsapp_cadastro', $env->json('data.zap_motivo'));
        $this->assertStringContainsString('/p/', $env->json('data.url'));

        Http::assertNothingSent();
    }

    public function test_flag_orcamento_whatsapp_auto_desliga_envio(): void
    {
        Http::fake();
        config([
            'erp.viazap.base_url' => 'https://viazap.test',
            'erp.viazap.token' => 'zpv_test_token',
            'erp.orcamento_whatsapp_auto' => false,
        ]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertFalse($env->json('data.zap_enviado'));
        $this->assertSame('desligado', $env->json('data.zap_motivo'));
        Http::assertNothingSent();
    }

    public function test_falha_viazap_nao_quebra_envio_do_link(): void
    {
        Mail::fake();
        Http::fake([
            '*/v1/messages' => Http::response(['error' => 'unavailable'], 503),
        ]);
        config([
            'erp.viazap.base_url' => 'https://viazap.test',
            'erp.viazap.token' => 'zpv_test_token',
            'erp.orcamento_whatsapp_auto' => true,
        ]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertSame('ENVIADO', $env->json('data.orcamento.status'));
        $this->assertFalse($env->json('data.zap_enviado'));
        $this->assertSame('falha_envio', $env->json('data.zap_motivo'));
        $this->assertStringContainsString('/p/', $env->json('data.url'));
        $this->assertStringContainsString('wa.me/', (string) $env->json('data.canal_url'));
    }

    public function test_replay_idempotente_viazap_retenta_com_novo_external_id(): void
    {
        Mail::fake();
        Http::fake([
            '*/v1/messages' => Http::sequence()
                ->push(['id' => 'msg_old', 'status' => 'sent'], 200)
                ->push(['id' => 'msg_new', 'status' => 'queued'], 202),
        ]);
        config([
            'erp.viazap.base_url' => 'https://viazap.test',
            'erp.viazap.token' => 'zpv_test_token',
            'erp.orcamento_whatsapp_auto' => true,
        ]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertTrue($env->json('data.zap_enviado'));
        $this->assertNull($env->json('data.zap_motivo'));

        Http::assertSentCount(2);
        $ids = [];
        Http::assertSent(function ($request) use (&$ids) {
            if (! str_contains($request->url(), '/v1/messages')) {
                return false;
            }
            $ids[] = (string) ($request->data()['external_id'] ?? '');

            return true;
        });
        $this->assertCount(2, $ids);
        $this->assertNotSame($ids[0], $ids[1]);
        $codigo = (string) Orcamento::query()->findOrFail($id)->codigo;
        $this->assertTrue(str_starts_with($ids[0], $codigo.':'));
        $this->assertTrue(str_starts_with($ids[1], $codigo.':'));
    }

    public function test_enviar_bloqueia_se_cadastro_do_cliente_incompleto(): void
    {
        $this->parceiro->update([
            'cnpj_cpf' => null,
            'tipo_pessoa' => 'PJ',
            'logradouro' => null,
            'numero' => null,
            'bairro' => null,
            'municipio' => null,
            'uf' => null,
            'cep' => null,
        ]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $dest = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/destinatarios-aprovacao");
        $dest->assertOk();
        $this->assertFalse($dest->json('data.parceiro_pronto.apto'));
        $this->assertNotEmpty($dest->json('data.parceiro_pronto.pendencias'));
        $this->assertContains('CNPJ (14 dígitos)', $dest->json('data.parceiro_pronto.pendencias'));

        $fail = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $fail->assertStatus(422);
        $fail->assertJsonValidationErrors(['cnpj_cpf', 'logradouro', 'cep']);
    }

    public function test_enviar_prospect_completo_ainda_bloqueia_prazo(): void
    {
        $this->parceiro->update(['is_prospect' => true, 'papel_cliente' => false]);

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $dest = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/destinatarios-aprovacao");
        $dest->assertOk();
        $this->assertTrue($dest->json('data.parceiro_pronto.apto'));
        $this->assertFalse($dest->json('data.cadastro_comercial.apto'));

        $fail = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $fail->assertStatus(422);
        $fail->assertJsonValidationErrors(['condicao_pagamento']);
    }

    public function test_enviar_bloqueia_se_proposta_sem_condicao_pagamento(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->apagarCondicoesComerciais($id);

        $dest = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/destinatarios-aprovacao");
        $dest->assertOk();
        $this->assertFalse($dest->json('data.orcamento_pronto.apto'));
        $this->assertContains('Condição de pagamento', $dest->json('data.orcamento_pronto.pendencias'));
        $this->assertContains('Forma de pagamento', $dest->json('data.orcamento_pronto.pendencias'));

        $fail = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $fail->assertStatus(422);
        $fail->assertJsonValidationErrors(['condicao_pagamento', 'forma_pagamento']);
    }

    public function test_enviar_bloqueia_se_faixa_zerada(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->zerarFaixasComerciais($id);

        $fail = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $fail->assertStatus(422);
        $fail->assertJsonValidationErrors(['faixas']);
    }

    public function test_enviar_bloqueia_revenda_sem_sku(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $orc = Orcamento::query()->with('itens')->findOrFail($id);
        $input = is_array($orc->input_snapshot) ? $orc->input_snapshot : [];
        $input['necessidade'] = 'REVENDA';
        $input['produto_id'] = 99999;
        $orc->input_snapshot = $input;
        $orc->save();
        foreach ($orc->itens as $item) {
            $job = is_array($item->input_snapshot) ? $item->input_snapshot : [];
            $job['necessidade'] = 'REVENDA';
            $job['produto_id'] = 99999;
            $item->input_snapshot = $job;
            $item->save();
        }

        $fail = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $fail->assertStatus(422);
        $fail->assertJsonValidationErrors(['produto_id']);
    }

    public function test_enviar_bloqueia_etiqueta_sem_faca_nem_saida(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->apagarFacaESaida($id);

        $dest = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/destinatarios-aprovacao");
        $dest->assertOk();
        $this->assertFalse($dest->json('data.orcamento_pronto.apto'));
        $this->assertContains('Faca', $dest->json('data.orcamento_pronto.pendencias'));
        $this->assertContains('Saída da etiqueta', $dest->json('data.orcamento_pronto.pendencias'));

        $fail = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $fail->assertStatus(422);
        $fail->assertJsonValidationErrors(['facas', 'saida_etiqueta']);
    }

    public function test_lembrete_nao_reaplica_prontidao_do_documento(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $token = $env->json('data.token');

        $this->apagarCondicoesComerciais($id);

        $lembrete = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $lembrete->assertOk();
        $this->assertTrue($lembrete->json('data.reutilizado'));
        $this->assertSame($token, $lembrete->json('data.token'));
    }

    private function apagarFacaESaida(int $id): void
    {
        $orc = Orcamento::query()->with('itens')->findOrFail($id);
        $input = is_array($orc->input_snapshot) ? $orc->input_snapshot : [];
        $orc->input_snapshot = $this->semFacaNemSaida($input);
        $orc->save();
        foreach ($orc->itens as $item) {
            $job = is_array($item->input_snapshot) ? $item->input_snapshot : [];
            $item->input_snapshot = $this->semFacaNemSaida($job);
            $item->save();
        }
    }

    /**
     * @param  array<string, mixed>  $input
     * @return array<string, mixed>
     */
    private function semFacaNemSaida(array $input): array
    {
        $input['facas'] = [];
        $input['faca_nova'] = false;
        unset($input['formato_faca'], $input['saida_etiqueta']);

        return $input;
    }

    private function apagarCondicoesComerciais(int $id): void
    {
        $orc = Orcamento::query()->with('itens')->findOrFail($id);
        $input = is_array($orc->input_snapshot) ? $orc->input_snapshot : [];
        unset($input['condicao_pagamento'], $input['forma_pagamento']);
        $orc->input_snapshot = $input;
        $orc->save();
        foreach ($orc->itens as $item) {
            $job = is_array($item->input_snapshot) ? $item->input_snapshot : [];
            unset($job['condicao_pagamento'], $job['forma_pagamento']);
            $item->input_snapshot = $job;
            $item->save();
        }
    }

    private function zerarFaixasComerciais(int $id): void
    {
        $orc = Orcamento::query()->with('itens')->findOrFail($id);
        $result = is_array($orc->result_snapshot) ? $orc->result_snapshot : [];
        $orc->result_snapshot = $this->faixasZeradas($result);
        $orc->save();
        foreach ($orc->itens as $item) {
            $job = is_array($item->result_snapshot) ? $item->result_snapshot : [];
            $item->result_snapshot = $this->faixasZeradas($job);
            $item->save();
        }
    }

    /**
     * @param  array<string, mixed>  $result
     * @return array<string, mixed>
     */
    private function faixasZeradas(array $result): array
    {
        $faixas = [];
        foreach ($result['faixas'] ?? [] as $fx) {
            if (! is_array($fx)) {
                continue;
            }
            $fx['valor_total'] = 0;
            $fx['valor_etiqueta'] = 0;
            $fx['valor_total_proposta'] = 0;
            $fx['valor_total_com_faca'] = 0;
            $fx['total'] = 0;
            $faixas[] = $fx;
        }
        $result['faixas'] = $faixas;

        return $result;
    }

    public function test_cliente_decide_modelos_antes_da_proposta(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $payload = $this->payload();
        $payload['modelos'] = 2;
        $payload['modelos_composicao'] = [
            ['nome' => 'maçã verde', 'percentual' => 30, 'valor_arte' => 90, 'tintas' => ['Preto']],
            ['nome' => 'abacate', 'percentual' => 70, 'valor_arte' => 10],
        ];

        $id = (int) $this->withHeaders($h)->postJson('/api/v1/orcamentos', $payload)->json('data.id');
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'nome_cliente' => 'Maria Compradora',
            'faixa_index' => 0,
        ])->assertStatus(422);

        $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'RECUSAR',
            'motivo' => 'arte',
        ])->assertStatus(422);

        $link = OrcamentoLinkAprovacao::query()->where('token', $token)->first();
        $this->assertNotNull($link);
        $this->assertTrue($link->ativo);
        $this->assertNull($link->usado_em);

        $um = $this->postJson("/api/v1/publico/orcamentos/{$token}/modelos/decidir", [
            'item_ordem' => 1,
            'modelo_ordem' => 1,
            'acao' => 'APROVAR',
        ]);
        $um->assertOk();
        $this->assertSame('APROVADO', $um->json('data.decisao'));
        $this->assertSame('APROVADO', $um->json('data.proposta.descricao.modelos_composicao.0.decisao'));
        $this->assertNull($um->json('data.proposta.descricao.modelos_composicao.1.decisao'));
        $this->assertSame(1, $um->json('data.modelos_cliente.aprovados'));
        $this->assertSame(1, $um->json('data.modelos_cliente.pendentes'));

        $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'nome_cliente' => 'Maria Compradora',
            'faixa_index' => 0,
        ])->assertStatus(422);

        $dois = $this->postJson("/api/v1/publico/orcamentos/{$token}/modelos/decidir", [
            'modelo_ordem' => 2,
            'acao' => 'REPROVAR',
        ]);
        $dois->assertOk();

        $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'nome_cliente' => 'Maria Compradora',
            'faixa_index' => 0,
        ])->assertStatus(422);

        $recusa = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'RECUSAR',
            'motivo' => 'Arte do abacate',
        ]);
        $recusa->assertOk();
        $this->assertSame('REPROVADO', $recusa->json('data.status'));

        $lista = $this->withHeaders($h)->getJson('/api/v1/orcamentos');
        $lista->assertOk();
        $row = collect($lista->json('data'))->firstWhere('id', $id);
        $this->assertSame(1, $row['modelos_cliente']['aprovados']);
        $this->assertSame(1, $row['modelos_cliente']['reprovados']);
        $this->assertSame(0, $row['modelos_cliente']['pendentes']);

        $orc = Orcamento::query()->findOrFail($id);
        $snap = $orc->input_snapshot;
        $snap['modelos_composicao'][0]['valor_arte'] = 120;
        $snap['modelos_composicao'][0]['decisao'] = 'REPROVADO';
        $edit = $payload;
        $edit['modelos_composicao'] = $snap['modelos_composicao'];
        $edit['modelos_composicao'][1]['nome'] = 'abacate novo';
        $edit['modelos_composicao'][1]['decisao'] = 'APROVADO';

        $upd = $this->withHeaders($h)->putJson("/api/v1/orcamentos/{$id}", $edit);
        $upd->assertOk();
        $salvo = $upd->json('data.input_snapshot.modelos_composicao');
        $this->assertSame('APROVADO', $salvo[0]['decisao']);
        $this->assertEqualsWithDelta(120.0, (float) $salvo[0]['valor_arte'], 0.01);
        $this->assertArrayNotHasKey('decisao', $salvo[1]);
        $this->assertSame('CALCULADO', $upd->json('data.status'));
        $this->assertNull($upd->json('data.modelos_cliente'));
    }

    public function test_complemento_fiscal_depois_do_aceite_preenche_so_vazios(): void
    {
        Http::fake();
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $this->postJson("/api/v1/publico/orcamentos/{$token}/complemento-fiscal", [
            'finalidade' => 'REVENDA',
            'email_xml' => 'xml@cliente.test',
        ])->assertStatus(409);

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Maria Compradora',
        ]);
        $ok->assertOk();
        $this->assertTrue($ok->json('data.complemento_fiscal.precisa'));
        $this->assertTrue($ok->json('data.complemento_fiscal.campos.finalidade'));
        $this->assertTrue($ok->json('data.complemento_fiscal.campos.email_xml'));

        $this->parceiro->refresh();
        $ieAntes = $this->parceiro->ie;
        $cnpjAntes = $this->parceiro->cnpj_cpf;

        $salvo = $this->postJson("/api/v1/publico/orcamentos/{$token}/complemento-fiscal", [
            'ie' => '0623078640033',
            'finalidade' => 'INDUSTRIALIZACAO',
            'email_xml' => 'nfe@cliente.test',
            'cnpj_cpf' => '00000000000000',
            'ie_status' => 'OK',
        ]);
        $salvo->assertOk();
        $this->assertFalse($salvo->json('data.complemento_fiscal.precisa'));

        $this->parceiro->refresh();
        $this->assertSame('0623078640033', $this->parceiro->ie);
        $this->assertSame(1, (int) $this->parceiro->ind_ie_dest);
        $this->assertSame('NAO_VERIFICADA', $this->parceiro->ie_status);
        $this->assertSame('INDUSTRIALIZACAO', $this->parceiro->finalidade);
        $this->assertSame('nfe@cliente.test', $this->parceiro->email_xml);
        $this->assertSame($cnpjAntes, $this->parceiro->cnpj_cpf);
        $this->assertSame($ieAntes, null);

        $this->postJson("/api/v1/publico/orcamentos/{$token}/complemento-fiscal", [
            'finalidade' => 'REVENDA',
            'email_xml' => 'outro@cliente.test',
            'ie' => 'ISENTO',
        ])->assertOk();

        $this->parceiro->refresh();
        $this->assertSame('INDUSTRIALIZACAO', $this->parceiro->finalidade);
        $this->assertSame('nfe@cliente.test', $this->parceiro->email_xml);
        $this->assertSame('0623078640033', $this->parceiro->ie);

        $this->getJson("/api/v1/publico/orcamentos/{$token}")->assertStatus(410);

        $orc = Orcamento::query()->findOrFail($id);
        $this->assertSame('APROVADO', $orc->status);
    }

    public function test_aceite_com_cadastro_fiscal_completo_encerra_o_link(): void
    {
        $this->parceiro->fill([
            'ie' => '0623078640033',
            'ind_ie_dest' => 1,
            'ie_status' => 'OK',
            'finalidade' => 'REVENDA',
            'email_xml' => 'xml@cliente.test',
            'ibge' => '3106705',
        ])->save();

        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $token = $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao")
            ->json('data.token');

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'Maria Compradora',
        ]);
        $ok->assertOk();
        $this->assertFalse($ok->json('data.complemento_fiscal.precisa'));

        $this->getJson("/api/v1/publico/orcamentos/{$token}")->assertStatus(410);
    }

    public function test_envio_nao_bloqueia_por_cadastro_fiscal_incompleto(): void
    {
        $id = $this->criarOrcamento();
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();
        $this->assertNotEmpty($env->json('data.token'));
    }
}
