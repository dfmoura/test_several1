<?php

namespace Tests\Feature;

use App\Models\AuditoriaEvento;
use App\Models\Empresa;
use App\Models\Role;
use App\Models\SetupFiscal;
use App\Models\User;
use App\Services\Fiscal\SetupFiscalHistoricoService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class HistoricoFiscalHttpTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->withoutMiddleware([ThrottleRequests::class, ValidateCsrfToken::class]);
        config([
            'literp.auth.mfa_required' => false,
            'literp.licenca.enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);
        $this->seed(RbacSeeder::class);
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Ltda',
            'nome_fantasia' => 'Lab',
            'crt' => 4,
            'ie' => '123',
            'cep' => '38400440',
            'logradouro' => 'Rua A',
            'municipio' => 'Uberlandia',
            'municipio_ibge' => '3170206',
            'uf' => 'MG',
            'email' => 'fiscal@example.test',
            'telefone' => '3499999999',
            'serie_nfe_default' => 1,
            'ativa' => true,
        ]);
    }

    public function test_historico_exige_login(): void
    {
        $this->getJson('/api/v1/empresa/setup-fiscal/historico')->assertUnauthorized();
    }

    public function test_historico_nao_grava_seed_nem_evento(): void
    {
        $this->loginAdmin();
        $this->assertSame(0, SetupFiscal::query()->count());

        $this->getJson('/api/v1/empresa/setup-fiscal/historico')
            ->assertOk()
            ->assertJsonPath('linhas', [])
            ->assertJsonPath('aviso', 'Ainda não há setup fiscal nesta instalação.');

        $this->assertSame(0, SetupFiscal::query()->count());
        $this->assertSame(0, AuditoriaEvento::query()->where('acao', 'like', 'setup_fiscal%')->count());
    }

    public function test_seed_aparece_como_vigencia_sem_inventar_ator(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();
        $this->assertSame(0, AuditoriaEvento::query()->where('acao', 'like', 'setup_fiscal%')->count());

        $res = $this->getJson('/api/v1/empresa/setup-fiscal/historico')->assertOk();
        $res->assertJsonPath('linhas.0.o_que', 'Setup passou a valer')
            ->assertJsonPath('linhas.0.quem', '—');
        $this->assertStringContainsString('CSOSN 102', (string) $res->json('linhas.0.resumo'));
        $this->assertStringContainsString('5102/6102', (string) $res->json('linhas.0.resumo'));
        $this->assertStringNotContainsString('{', (string) $res->json('linhas.0.resumo'));
        $this->assertSame(1, SetupFiscal::query()->count());
    }

    public function test_rascunho_e_ativar_entram_com_frase_humana(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();

        $this->putJson('/api/v1/empresa/setup-fiscal', [
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'csosn' => '102',
        ])->assertOk();

        $evento = AuditoriaEvento::query()->where('acao', 'setup_fiscal.rascunho')->first();
        $this->assertNotNull($evento);
        $this->assertSame('5102', $evento->after['cfop_interna'] ?? null);
        $this->assertArrayNotHasKey('id', $evento->after ?? []);

        $this->postJson('/api/v1/empresa/setup-fiscal/ativar')->assertOk();

        $res = $this->getJson('/api/v1/empresa/setup-fiscal/historico')->assertOk();
        $oQue = collect($res->json('linhas'))->pluck('o_que')->all();
        $this->assertContains('Ativou o setup', $oQue);
        $this->assertContains('Salvou rascunho', $oQue);
        $this->assertContains('Setup passou a valer', $oQue);

        $ativar = collect($res->json('linhas'))->firstWhere('o_que', 'Ativou o setup');
        $this->assertSame('historico-admin@test.local', $ativar['quem'] ?? null);
        $this->assertStringContainsString('5102/6102', (string) ($ativar['resumo'] ?? ''));
        $this->assertStringContainsString('Sem mudança de código', (string) ($ativar['resumo'] ?? ''));
    }

    public function test_evento_antigo_curto_nao_quebra_resumo(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();
        $setup = SetupFiscal::query()->first();
        $this->assertNotNull($setup);

        AuditoriaEvento::query()->create([
            'acao' => SetupFiscalHistoricoService::ACAO_ATIVAR,
            'actor_email' => 'contador@example.test',
            'alvo_tipo' => 'setup_fiscal',
            'alvo_id' => $setup->id,
            'before' => ['crt' => 4, 'csosn' => '102', 'cfop_interna' => '5102', 'cfop_interestadual' => '6102'],
            'after' => ['crt' => 4, 'csosn' => '102', 'status' => 'ATIVO'],
        ]);

        $res = $this->getJson('/api/v1/empresa/setup-fiscal/historico')->assertOk();
        $ativar = collect($res->json('linhas'))->firstWhere('o_que', 'Ativou o setup');
        $this->assertSame('contador@example.test', $ativar['quem'] ?? null);
        $this->assertStringContainsString('CSOSN 102', (string) ($ativar['resumo'] ?? ''));
        $this->assertStringContainsString('5102/6102', (string) ($ativar['resumo'] ?? ''));
        $this->assertFalse(collect($res->json('linhas'))->contains(fn ($l) => ($l['id'] ?? '') === 'vig-'.$setup->id));
    }

    public function test_faturamento_e_financeiro_leem_historico_como_a_ficha(): void
    {
        $this->loginRole('FATURAMENTO', 'fat-historico@test.local');
        $this->getJson('/api/v1/empresa/setup-fiscal/historico')->assertOk();
    }

    public function test_compras_nao_le_historico(): void
    {
        $this->loginRole('COMPRAS', 'compras-historico@test.local');
        $this->getJson('/api/v1/empresa/setup-fiscal/historico')->assertForbidden();
    }

    private function loginAdmin(): void
    {
        $this->loginRole('ADMIN', 'historico-admin@test.local');
    }

    private function loginRole(string $codigo, string $email): void
    {
        $user = User::query()->create([
            'name' => 'User '.$codigo,
            'email' => $email,
            'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(),
            'role_id' => Role::query()->where('codigo', $codigo)->value('id'),
        ]);

        $this->withHeaders([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost/',
            'Accept' => 'application/json',
        ]);
        $login = $this->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])->assertOk();
        $nome = (string) config('session.cookie');
        $this->withCookie($nome, (string) $login->getCookie($nome)->getValue());
    }
}
