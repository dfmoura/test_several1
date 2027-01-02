<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Parceiro;
use App\Models\PreOrcamento;
use App\Models\User;
use App\Models\WhatsAppConversa;
use App\Models\WhatsAppMensagem;
use App\Services\Consulta\BrasilApiClient;
use App\Services\WhatsApp\WhatsAppTexto;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class WhatsAppAtendimentoTest extends TestCase
{
    use RefreshDatabase;

    private const SEGREDO = 'segredo-de-teste-com-mais-de-32-caracteres';

    private Empresa $empresa;

    private int $seq = 0;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'erp.whatsapp_atendimento.modo' => 'teste',
            'erp.whatsapp_atendimento.numeros_teste' => '31999990000',
            'erp.whatsapp_atendimento.webhook_secret' => self::SEGREDO,
            'erp.whatsapp_atendimento.gateway_url' => 'https://zap.test',
            'erp.whatsapp_atendimento.gateway_token' => 'tok',
            'erp.whatsapp_atendimento.empresa_codigo' => 'EMP-WA1',
            'erp.whatsapp_atendimento.ia' => false,
        ]);

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-WA1',
            'razao_social' => 'RLP Etiquetas',
            'nome_fantasia' => 'RLP',
            'cnpj' => '00000000000191',
            'situacao' => 'ATIVA',
            'email' => 'comercial@rlp.test',
            'telefone' => '3133334444',
            'municipio' => 'Betim',
            'uf' => 'MG',
        ]);

        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==');
        Http::fake([
            'zap.test/v1/messages' => Http::response(['id' => 1, 'status' => 'queued'], 202),
            'zap.test/v1/midia/*' => Http::response($png, 200),
            'zap.test/v1/status' => Http::response(['state' => 'open'], 200),
            '*' => Http::response([], 404),
        ]);
        Storage::fake('local');

        $consulta = Mockery::mock(BrasilApiClient::class);
        $consulta->shouldReceive('getCep')->andReturn([
            'cep' => '32600000', 'logradouro' => 'Rua A', 'bairro' => 'Centro',
            'localidade' => 'Betim', 'uf' => 'MG', 'ibge' => '3106705',
        ]);
        $consulta->shouldReceive('getCnpj')->andReturn([
            'razao_social' => 'Doces Ltda', 'cep' => '32600000', 'logradouro' => 'Rua B',
            'numero' => '20', 'bairro' => 'Centro', 'municipio' => 'BETIM', 'uf' => 'MG', 'ibge' => '3106705',
        ]);
        $this->app->instance(BrasilApiClient::class, $consulta);
    }

    public function test_webhook_exige_assinatura(): void
    {
        $this->postJson('/api/v1/webhooks/whatsapp', ['message_id' => 'x'])->assertStatus(401);
    }

    public function test_desligado_e_numero_fora_do_teste_nao_respondem(): void
    {
        $this->enviar('oi', ['telefone' => '5531988887777'])->assertJsonPath('status', 'ignorada');
        config(['erp.whatsapp_atendimento.modo' => 'desligado']);
        $this->enviar('oi')->assertJsonPath('status', 'desligado');
        $this->assertSame(0, WhatsAppMensagem::query()->count());
        Http::assertNothingSent();
    }

    public function test_cliente_novo_gera_pre_orcamento(): void
    {
        foreach ([
            'Oi', 'sim', 'Pote de doce', '10x12', 'papel', '4', 'não',
        ] as $t) {
            $this->enviar($t)->assertStatus(202);
        }
        $this->enviar('', ['tipo' => 'image', 'midia_ref' => str_repeat('a', 40), 'midia_mime' => 'image/png']);
        $this->enviar('5');
        $this->assertStringContainsString('outra arte', $this->ultimaResposta());
        $this->enviar('não');
        $this->assertStringContainsString('outra etiqueta', $this->ultimaResposta());
        $this->enviar('não');
        $this->assertStringContainsString('CPF ou o CNPJ', $this->ultimaResposta());
        foreach (['529.982.247-25', '32600-000', 'sim', '10', 'não'] as $t) {
            $this->enviar($t);
        }
        $this->assertStringContainsString('nome completo', $this->ultimaResposta());
        foreach (['Ana Souza', 'ana@teste.com'] as $t) {
            $this->enviar($t);
        }
        $this->assertStringContainsString('5 etiquetas', $this->ultimaResposta());
        $this->assertStringContainsString('Material: papel', $this->ultimaResposta());
        $this->assertStringContainsString('Ana Souza', $this->ultimaResposta());
        $this->enviar('sim');

        $pre = PreOrcamento::query()->sole();
        $this->assertSame(5, $pre->quantidade);
        $this->assertSame('etiquetas', $pre->quantidade_unidade);
        $this->assertSame('papel', $pre->material);
        $this->assertSame(4, $pre->cores);
        $this->assertFalse($pre->acabamento);
        $this->assertSame('10x12 cm', $pre->tamanho_texto);
        $this->assertSame('31999990000', $pre->whatsapp);
        $this->assertCount(1, $pre->itens);
        $this->assertCount(1, $pre->itens[0]['modelos']);
        $this->assertSame(5, $pre->itens[0]['modelos'][0]['quantidade']);
        Storage::disk('local')->assertExists($pre->arte_path);
        $parceiro = Parceiro::query()->findOrFail($pre->parceiro_id);
        $this->assertSame('52998224725', $parceiro->cnpj_cpf);
        $this->assertSame('Ana Souza', $parceiro->razao_social);
        $this->assertSame('Betim', $parceiro->municipio);
        $this->assertSame('Ana Souza', $parceiro->contato_nome);
        $this->assertStringContainsString($pre->codigo, $this->ultimaResposta());
    }

    public function test_cnpj_preenche_endereco(): void
    {
        foreach (['quero um orçamento', 'Garrafa de vinho 8x10', 'plástico', '2', 'sim, verniz', 'depois', '20000 etiquetas', 'não', 'não', '11.222.333/0001-81', 'sim', 'Bruno', 'b@teste.com', 'sim'] as $t) {
            $this->enviar($t);
        }
        $pre = PreOrcamento::query()->sole();
        $this->assertSame(20000, $pre->quantidade);
        $this->assertSame('etiquetas', $pre->quantidade_unidade);
        $this->assertSame('plastico', $pre->material);
        $this->assertTrue($pre->acabamento);
        $this->assertSame('verniz', $pre->acabamento_texto);
        $this->assertSame('Doces Ltda', $pre->parceiro->razao_social);
        $this->assertSame('20', $pre->parceiro->numero);
        $this->assertSame('Bruno', $pre->parceiro->contato_nome);
    }

    public function test_duas_artes_e_duas_etiquetas_viram_itens_e_modelos(): void
    {
        $this->parceiro();
        foreach ([
            'oi', '2',
            'Pote', '10x10', 'papel', '1', 'não', 'depois', '10',
            'sim', 'depois', '5',
            'não',
            'sim',
            'Caixa', '5x5', 'plástico', '2', 'não', 'depois', '20',
            'não', 'não', 'sim',
        ] as $t) {
            $this->enviar($t);
        }
        $pre = PreOrcamento::query()->sole();
        $this->assertCount(2, $pre->itens);
        $this->assertCount(2, $pre->itens[0]['modelos']);
        $this->assertSame(10, $pre->itens[0]['modelos'][0]['quantidade']);
        $this->assertSame(5, $pre->itens[0]['modelos'][1]['quantidade']);
        $this->assertSame('Caixa', $pre->itens[1]['uso_etiqueta']);
        $this->assertSame(20, $pre->itens[1]['modelos'][0]['quantidade']);
        $this->assertSame(35, $pre->quantidade);
        $this->assertSame('etiquetas', $pre->quantidade_unidade);
    }

    public function test_cliente_existente_sem_nono_digito_e_reconhecido(): void
    {
        $this->parceiro(['contato_nome' => 'Carla Lima']);
        $this->enviar('oi', ['telefone' => '553199990000']);
        $this->assertStringContainsString('Carla', $this->ultimaResposta());
        foreach (['2', 'Caixa de sabonete', '5x5', 'não sei', 'não sei', 'não', 'depois', '12 rolos', 'não', 'não', 'sim'] as $t) {
            $this->enviar($t, ['telefone' => '553199990000']);
        }
        $pre = PreOrcamento::query()->sole();
        $this->assertSame(12, $pre->quantidade);
        $this->assertSame('rolos', $pre->quantidade_unidade);
        $this->assertNull($pre->material);
        $this->assertSame(1, Parceiro::query()->count());
    }

    public function test_repeticao_de_pedido(): void
    {
        $p = $this->parceiro();
        \App\Models\Orcamento::query()->create([
            'empresa_id' => $this->empresa->id, 'ano' => 2026, 'numero' => 1, 'codigo' => 'ORC-2026-00001',
            'versao' => 1, 'parceiro_id' => $p->id, 'cliente_nome' => $p->razao_social,
            'status' => \App\Models\Orcamento::STATUS_APROVADO,
            'input_snapshot' => ['medida' => '5X3', 'faixas' => [['quantidade' => 15000]]],
            'result_snapshot' => [], 'prazo_entrega_dias' => 10, 'validade_dias' => 7,
        ]);
        foreach (['oi', '1', '1', 'sim', 'papel', '3', 'não', 'sim'] as $t) {
            $this->enviar($t);
        }
        $pre = PreOrcamento::query()->sole();
        $this->assertSame(15000, $pre->quantidade);
        $this->assertSame('etiquetas', $pre->quantidade_unidade);
        $this->assertStringContainsString('ORC-2026-00001', $pre->uso_etiqueta);
    }

    public function test_ia_interpreta_e_nao_pode_inventar_preco(): void
    {
        config(['erp.whatsapp_atendimento.ia' => true]);
        \App\Models\IaProvedor::query()->create([
            'nome' => 'Teste', 'provedor' => 'openai', 'modelo' => 'x',
            'api_key_criptografada' => 'x', 'api_key_mascara' => 'x', 'prioridade' => 1, 'ativo' => true,
        ]);
        $ia = Mockery::mock(\App\Services\Ia\IaClient::class);
        $ia->shouldReceive('chat')->andReturnUsing(function (array $msgs) {
            if (str_contains($msgs[0]['content'], 'interpreta')) {
                return ['texto' => '{"intencao":"orcamento","uso":"pote de mel","tamanho":"6x4 cm","rolos":20}'];
            }

            return ['texto' => 'Custa R$ 50'];
        });
        $this->app->instance(\App\Services\Ia\IaClient::class, $ia);

        $this->enviar('preciso de umas etiquetas para o meu mel');
        $estado = WhatsAppConversa::query()->sole()->estado;
        $this->assertSame('pote de mel', $estado['uso_etiqueta']);
        $this->assertSame(20, $estado['quantidade']);
        $this->assertSame('rolos', $estado['quantidade_unidade']);
        $this->assertStringNotContainsString('R$', $this->ultimaResposta());
    }

    public function test_documento_de_outro_parceiro_nao_altera_cadastro(): void
    {
        $outro = $this->parceiro(['whatsapp' => '31911112222', 'telefone' => null, 'cnpj_cpf' => '52998224725']);
        foreach (['quero orçamento', 'Pote', '10x10', 'papel', '1', 'não', 'depois', '10', 'não', 'não', '52998224725', '32600000', 'sim', '1', 'não', 'Ana', 'a@b.com', 'sim'] as $t) {
            $this->enviar($t);
        }
        $pre = PreOrcamento::query()->sole();
        $this->assertNull($pre->parceiro_id);
        $this->assertSame('31911112222', $outro->fresh()->whatsapp);
    }

    public function test_fornecedor_nao_recebe_resposta(): void
    {
        config(['erp.whatsapp_atendimento.modo' => 'ativo']);
        $this->parceiro(['papel_cliente' => false, 'papel_fornecedor' => true]);
        $this->enviar('bom dia');
        Http::assertNothingSent();
        $this->assertTrue(WhatsAppConversa::query()->sole()->pausada());
    }

    public function test_no_modo_teste_colaborador_simula_cliente_novo(): void
    {
        $colaborador = $this->parceiro(['papel_cliente' => false, 'papel_colaborador' => true]);
        foreach (['quero orçamento', 'Pote', '10x10', 'papel', '1', 'não', 'depois', '10', 'não', 'não', '52998224725', '32600000', 'sim', '1', 'não', 'Ana', 'a@b.com', 'sim'] as $t) {
            $this->enviar($t);
        }
        $pre = PreOrcamento::query()->sole();
        $this->assertNotNull($pre->parceiro_id);
        $this->assertNotSame($colaborador->id, $pre->parceiro_id);
        $this->assertSame('11222333000181', $colaborador->fresh()->cnpj_cpf);
    }

    public function test_equipe_respondendo_pausa_o_atendimento(): void
    {
        $this->enviar('oi');
        $this->enviar('Oi, aqui é o João', ['da_equipe' => true])->assertJsonPath('status', 'pausada');
        $this->enviar('sim');
        Http::assertSentCount(1);
    }

    public function test_mensagem_duplicada_responde_uma_vez(): void
    {
        $this->enviar('oi', ['message_id' => 'dup']);
        $this->enviar('oi', ['message_id' => 'dup'])->assertJsonPath('status', 'duplicada');
        Http::assertSentCount(1);
    }

    public function test_comercial_ve_e_assume(): void
    {
        Permission::findOrCreate('orcamento.ler', 'web');
        Permission::findOrCreate('orcamento.escrever', 'web');
        $user = User::query()->create([
            'codigo' => 'USR-WA1', 'name' => 'Comercial', 'email' => 'c@rlp.test',
            'password' => bcrypt('secret'), 'ativo' => true, 'empresa_default_id' => $this->empresa->id,
        ]);
        $user->givePermissionTo(['orcamento.ler', 'orcamento.escrever']);
        $user->empresas()->attach($this->empresa->id);

        $this->parceiro();
        foreach (['oi', '2', 'Pote', '10x10', 'papel', '2', 'não', 'depois', '10', 'não', 'não', 'sim'] as $t) {
            $this->enviar($t);
        }
        $pre = PreOrcamento::query()->sole();

        Sanctum::actingAs($user);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->getJson('/api/v1/pre-orcamentos', $h)->assertOk()->assertJsonPath('data.0.id', $pre->id);
        $this->getJson("/api/v1/pre-orcamentos/{$pre->id}", $h)
            ->assertOk()
            ->assertJsonPath('data.quantidade', 10)
            ->assertJsonPath('data.quantidade_unidade', 'etiquetas')
            ->assertJsonPath('data.quantidade_rotulo', '10 etiquetas')
            ->assertJsonPath('data.quantidade_etiquetas', 10)
            ->assertJsonPath('data.material', 'papel')
            ->assertJsonPath('data.cores', 2)
            ->assertJsonPath('data.acabamento', false)
            ->assertJsonPath('data.itens.0.uso_etiqueta', 'Pote')
            ->assertJsonPath('data.itens.0.modelos.0.quantidade', 10)
            ->assertJsonPath('data.itens.0.modelos.0.quantidade_unidade', 'etiquetas');
        $this->postJson("/api/v1/pre-orcamentos/{$pre->id}/assumir", [], $h)->assertOk();
        $this->assertTrue(WhatsAppConversa::query()->sole()->pausada());
        $this->getJson('/api/v1/whatsapp-atendimento', $h)->assertOk()
            ->assertJsonPath('data.conexao', 'open')
            ->assertJsonPath('data.conversas.0.pausada', true);
        $this->postJson("/api/v1/pre-orcamentos/{$pre->id}/encerrar", [], $h)->assertOk();
        $this->assertFalse(WhatsAppConversa::query()->sole()->pausada());
    }

    public function test_menu_so_aparece_com_atendimento_ligado_na_empresa(): void
    {
        Permission::findOrCreate('orcamento.ler', 'web');
        $user = User::query()->create([
            'codigo' => 'USR-WA2', 'name' => 'Comercial', 'email' => 'm@rlp.test',
            'password' => bcrypt('secret'), 'ativo' => true, 'empresa_default_id' => $this->empresa->id,
        ]);
        $user->givePermissionTo('orcamento.ler');
        $user->empresas()->attach($this->empresa->id);
        Sanctum::actingAs($user);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];

        $this->getJson('/api/v1/auth/me', $h)->assertOk()->assertJsonPath('produto_flexorc.pre_orcamentos', true);

        config(['erp.whatsapp_atendimento.modo' => 'desligado']);
        $this->getJson('/api/v1/auth/me', $h)->assertOk()->assertJsonPath('produto_flexorc.pre_orcamentos', false);
    }

    public function test_orcamento_novo_vincula_o_pre_orcamento(): void
    {
        Permission::findOrCreate('orcamento.ler', 'web');
        Permission::findOrCreate('orcamento.escrever', 'web');
        $user = User::query()->create([
            'codigo' => 'USR-WA3', 'name' => 'Comercial', 'email' => 'v@rlp.test',
            'password' => bcrypt('secret'), 'ativo' => true, 'empresa_default_id' => $this->empresa->id,
        ]);
        $user->givePermissionTo(['orcamento.ler', 'orcamento.escrever']);
        $user->empresas()->attach($this->empresa->id);

        $parceiro = $this->parceiro();
        foreach (['oi', '2', 'Pote', '10x10', 'papel', '2', 'não', 'depois', '10', 'não', 'não', 'sim'] as $t) {
            $this->enviar($t);
        }
        $pre = PreOrcamento::query()->sole();
        $this->assertSame($parceiro->id, $pre->parceiro_id);

        $orc = \App\Models\Orcamento::query()->create([
            'empresa_id' => $this->empresa->id, 'ano' => 2026, 'numero' => 2, 'codigo' => 'ORC-2026-00002',
            'versao' => 1, 'parceiro_id' => $parceiro->id, 'cliente_nome' => $parceiro->razao_social,
            'status' => \App\Models\Orcamento::STATUS_RASCUNHO ?? 'RASCUNHO',
            'input_snapshot' => [], 'result_snapshot' => [], 'prazo_entrega_dias' => 10, 'validade_dias' => 7,
        ]);

        Sanctum::actingAs($user);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->postJson("/api/v1/pre-orcamentos/{$pre->id}/vincular", ['orcamento_id' => $orc->id], $h)
            ->assertOk()
            ->assertJsonPath('data.status', 'CONVERTIDO');
        $this->postJson("/api/v1/pre-orcamentos/{$pre->id}/vincular", ['orcamento_id' => $orc->id], $h)
            ->assertStatus(422);
    }

    public function test_leitura_de_tamanho_e_quantidade(): void
    {
        $this->assertSame(100.0, WhatsAppTexto::tamanho('10 x 12')['largura_mm']);
        $this->assertSame(50.0, WhatsAppTexto::tamanho('50x30mm')['largura_mm']);
        $this->assertSame(15000, WhatsAppTexto::quantidade('15 mil')['quantidade']);
        $this->assertSame('etiquetas', WhatsAppTexto::quantidade('15 mil')['unidade']);
        $this->assertSame(12000, WhatsAppTexto::quantidade('12.000 etiquetas')['quantidade']);
        $this->assertSame(20, WhatsAppTexto::quantidade('20')['quantidade']);
        $this->assertSame('etiquetas', WhatsAppTexto::quantidade('20')['unidade']);
        $this->assertSame(8, WhatsAppTexto::quantidade('8 rolos')['quantidade']);
        $this->assertSame('rolos', WhatsAppTexto::quantidade('8 rolos')['unidade']);
        $this->assertNull(WhatsAppTexto::quantidade('10x12', false));
        $this->assertSame('papel', WhatsAppTexto::material('papel'));
        $this->assertSame('plastico', WhatsAppTexto::material('plástico'));
        $this->assertSame(4, WhatsAppTexto::cores('4 cores'));
        $this->assertTrue(WhatsAppTexto::naoSei('não sei'));
    }

    private function parceiro(array $extra = []): Parceiro
    {
        return Parceiro::query()->create(array_merge([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-WA1',
            'razao_social' => 'Cliente Zap',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'whatsapp' => '31999990000',
            'cnpj_cpf' => '11222333000181',
            'logradouro' => 'Rua C',
            'numero' => '5',
            'municipio' => 'Betim',
            'uf' => 'MG',
            'email' => 'cliente@teste.com',
        ], $extra));
    }

    private function enviar(string $texto, array $extra = []): TestResponse
    {
        $corpo = json_encode(array_merge([
            'message_id' => 'm'.(++$this->seq),
            'telefone' => '5531999990000',
            'nome' => 'Ana',
            'da_equipe' => false,
            'tipo' => 'text',
            'texto' => $texto,
        ], $extra));
        $ts = (string) time();

        return $this->call('POST', '/api/v1/webhooks/whatsapp', [], [], [], [
            'CONTENT_TYPE' => 'application/json',
            'HTTP_ACCEPT' => 'application/json',
            'HTTP_X_WHATSAPP_TIMESTAMP' => $ts,
            'HTTP_X_WHATSAPP_SIGNATURE' => hash_hmac('sha256', $ts.'.'.$corpo, self::SEGREDO),
        ], $corpo);
    }

    private function ultimaResposta(): string
    {
        $ultima = collect(Http::recorded())
            ->map(fn ($par) => $par[0])
            ->filter(fn (Request $r) => str_ends_with($r->url(), '/v1/messages'))
            ->last();

        return (string) ($ultima['body'] ?? '');
    }
}
