<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EmpresaContaFinanceira;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\User;
use App\Services\Cadastros\NaturezaGerencialService;
use App\Services\Comercial\Orcamento\OrcamentoCatalogoAdminService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OrcamentoProspectAceiteTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $comercial;

    protected function setUp(): void
    {
        parent::setUp();

        foreach (['orcamento.ler', 'orcamento.escrever', 'parceiro.ler', 'parceiro.escrever'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-PRA1',
            'razao_social' => 'Empresa Prospect Aceite',
            'nome_fantasia' => 'PRA',
            'cnpj' => '00000000000191',
            'situacao' => 'ATIVA',
            'municipio' => 'Betim',
            'uf' => 'MG',
        ]);
        app(OrcamentoCatalogoAdminService::class)->seedFromJson(null, false, $this->empresa->id);
        app(NaturezaGerencialService::class)->seedCatalog();

        EmpresaContaFinanceira::query()->create([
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

        $this->comercial = User::query()->create([
            'codigo' => 'USR-PRA1',
            'name' => 'Comercial PRA',
            'email' => 'comercial.pra@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->comercial->givePermissionTo(['orcamento.ler', 'orcamento.escrever', 'parceiro.ler', 'parceiro.escrever']);
        $this->comercial->empresas()->attach($this->empresa->id);
    }

    public function test_prospect_envia_e_aceite_promove_o_mesmo_cadastro(): void
    {
        [$id, $token, $parceiroId] = $this->enviarProspect();

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertOk();
        $this->assertTrue($pub->json('data.cadastro_aceite.precisa'));

        $semCadastro = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'João Silva',
        ]);
        $semCadastro->assertStatus(422);
        $this->assertSame('VISUALIZADO', Orcamento::query()->findOrFail($id)->status);

        $ok = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'João Silva',
            'cadastro' => $this->cadastroAceite(),
        ]);
        $ok->assertOk();
        $this->assertSame('APROVADO', $ok->json('data.status'));

        $parceiro = Parceiro::query()->findOrFail($parceiroId);
        $this->assertFalse((bool) $parceiro->is_prospect);
        $this->assertTrue((bool) $parceiro->papel_cliente);
        $this->assertSame('60746948000112', $parceiro->cnpj_cpf);
        $this->assertSame(1, Parceiro::query()->where('empresa_id', $this->empresa->id)->count());
        $this->assertSame('AGUARDA_ADIANTAMENTO', Orcamento::query()->findOrFail($id)->financeiro_status);
    }

    public function test_aceite_bloqueia_cnpj_ja_cadastrado_e_uf_diferente(): void
    {
        Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-EXIST',
            'razao_social' => 'Cliente Existente',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'cnpj_cpf' => '60746948000112',
            'tipo_pessoa' => 'PJ',
        ]);

        [, $token] = $this->enviarProspect();

        $dup = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'João Silva',
            'cadastro' => $this->cadastroAceite(),
        ]);
        $dup->assertStatus(422);
        $dup->assertJsonValidationErrors(['cnpj_cpf']);

        $uf = $this->cadastroAceite();
        $uf['cnpj_cpf'] = '19131243000197';
        $uf['uf'] = 'SP';
        $ufDiff = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'APROVAR',
            'faixa_index' => 0,
            'nome_cliente' => 'João Silva',
            'cadastro' => $uf,
        ]);
        $ufDiff->assertStatus(422);
        $ufDiff->assertJsonValidationErrors(['uf']);
    }

    public function test_recusa_nao_exige_cadastro_e_comercial_completa_no_envio(): void
    {
        [$id, $token] = $this->enviarProspect();

        $recusa = $this->postJson("/api/v1/publico/orcamentos/{$token}/decidir", [
            'acao' => 'RECUSAR',
            'motivo' => 'Preço',
        ]);
        $recusa->assertOk();

        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $outro = $this->criarProspectOrcamento($h, 'Padaria Beta', '31988886666');

        $completa = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$outro}/completar-cadastro-cliente", $this->cadastroAceite([
            'cnpj_cpf' => '19131243000197',
            'razao_social' => 'Padaria Beta LTDA',
        ]));
        $completa->assertOk();
        $this->assertTrue($completa->json('data.destinatarios.cadastro_comercial.apto'));

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$outro}/enviar-aprovacao");
        $env->assertOk();
    }

    public function test_reabrir_preparacao_invalida_link_do_prospect(): void
    {
        [$id, $token] = $this->enviarProspect();

        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $reabre = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/reabrir-preparacao");
        $reabre->assertOk();
        $this->assertSame('CALCULADO', $reabre->json('data.status'));

        $pub = $this->getJson("/api/v1/publico/orcamentos/{$token}");
        $pub->assertStatus(410);
    }

    public function test_completar_cadastro_exige_permissao_de_parceiro(): void
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $id = $this->criarProspectOrcamento($h, 'Padaria Sem Parceiro Write');

        $soOrcamento = User::query()->create([
            'codigo' => 'USR-PRA3',
            'name' => 'Só orçamento',
            'email' => 'so.orc.pra@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $soOrcamento->givePermissionTo(['orcamento.ler', 'orcamento.escrever']);
        $soOrcamento->empresas()->attach($this->empresa->id);

        Sanctum::actingAs($soOrcamento);
        $this->withHeaders($h)
            ->postJson("/api/v1/orcamentos/{$id}/completar-cadastro-cliente", $this->cadastroAceite())
            ->assertForbidden();
    }

    public function test_outra_empresa_nao_completa_cadastro(): void
    {
        [$id] = $this->enviarProspect();

        $outra = Empresa::query()->create([
            'codigo' => 'EMP-PRA2',
            'razao_social' => 'Outra',
            'nome_fantasia' => 'OUT',
            'cnpj' => '00000000000272',
            'situacao' => 'ATIVA',
        ]);
        $user = User::query()->create([
            'codigo' => 'USR-PRA2',
            'name' => 'Outro',
            'email' => 'outro.pra@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $outra->id,
        ]);
        $user->givePermissionTo(['orcamento.escrever', 'parceiro.escrever']);
        $user->empresas()->attach($outra->id);

        Sanctum::actingAs($user);
        $this->withHeaders(['X-Empresa-Id' => (string) $outra->id])
            ->postJson("/api/v1/orcamentos/{$id}/reabrir-preparacao")
            ->assertNotFound();
    }

    /** @return array{0: int, 1: string, 2: int} */
    private function enviarProspect(): array
    {
        Sanctum::actingAs($this->comercial);
        $h = ['X-Empresa-Id' => (string) $this->empresa->id];
        $id = $this->criarProspectOrcamento($h, 'Padaria do João');
        $parceiroId = (int) Orcamento::query()->findOrFail($id)->parceiro_id;

        $dest = $this->withHeaders($h)->getJson("/api/v1/orcamentos/{$id}/destinatarios-aprovacao");
        $dest->assertOk();
        $this->assertTrue($dest->json('data.parceiro_pronto.apto'));
        $this->assertFalse($dest->json('data.cadastro_comercial.apto'));
        $this->assertTrue($dest->json('data.cadastro_aceite.precisa'));
        $this->assertSame('Betim', $dest->json('data.cadastro_aceite.municipio'));
        $this->assertSame('MG', $dest->json('data.cadastro_aceite.uf'));

        $env = $this->withHeaders($h)->postJson("/api/v1/orcamentos/{$id}/enviar-aprovacao");
        $env->assertOk();

        return [$id, (string) $env->json('data.token'), $parceiroId];
    }

    /** @param  array<string, string>  $h */
    private function criarProspectOrcamento(array $h, string $nome, string $whatsapp = '31999997777'): int
    {
        $pros = $this->withHeaders($h)->postJson('/api/v1/parceiros/prospect-rapido', [
            'nome' => $nome,
            'whatsapp' => $whatsapp,
            'municipio' => 'Betim',
            'uf' => 'MG',
        ]);
        $pros->assertCreated();
        $this->assertTrue($pros->json('data.is_prospect'));

        $fx = json_decode(
            (string) file_get_contents(dirname(__DIR__).'/fixtures/orcamento_brahva.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );

        $create = $this->withHeaders($h)->postJson('/api/v1/orcamentos', [
            'parceiro_id' => $pros->json('data.id'),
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
        ]);
        $create->assertCreated();

        return (int) $create->json('data.id');
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array<string, mixed>
     */
    private function cadastroAceite(array $overrides = []): array
    {
        return array_merge([
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => '60746948000112',
            'razao_social' => 'Padaria do João LTDA',
            'cep' => '32600000',
            'logradouro' => 'Rua Teste Comercial',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Betim',
            'uf' => 'MG',
        ], $overrides);
    }
}
