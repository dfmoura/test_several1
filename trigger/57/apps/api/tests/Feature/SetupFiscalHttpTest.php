<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Role;
use App\Models\SetupFiscal;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SetupFiscalHttpTest extends TestCase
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

    public function test_get_setup_semeia_crt4_sem_mudar_csosn(): void
    {
        $this->loginAdmin();

        $this->getJson('/api/v1/empresa/setup-fiscal')
            ->assertOk()
            ->assertJsonPath('vigente.csosn', '102')
            ->assertJsonPath('vigente.cst_pis', '07')
            ->assertJsonPath('diagnostico.apto', true)
            ->assertJsonPath('previa_saida.interna.cfop', '5102')
            ->assertJsonPath('previa_saida.interna.csosn', '102')
            ->assertJsonPath('previa_saida.interna.cst_pis', '07')
            ->assertJsonPath('previa_saida.interna.incluir_ipi', false)
            ->assertJsonPath('previa_saida.interestadual.cfop', '6102')
            ->assertJsonPath('previa_saida.rascunho_pendente', false);

        $this->getJson('/api/v1/empresa/aptidao')
            ->assertOk()
            ->assertJsonPath('itens.setup_fiscal', true);
    }

    public function test_rascunho_nao_altera_setup_ativo(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();

        $this->putJson('/api/v1/empresa/setup-fiscal', [
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'csosn' => '102',
        ])->assertOk()
            ->assertJsonPath('rascunho.status', 'RASCUNHO')
            ->assertJsonPath('vigente.csosn', '102')
            ->assertJsonPath('previa_saida.interna.csosn', '102')
            ->assertJsonPath('previa_saida.rascunho_pendente', true);

        $this->assertSame(1, SetupFiscal::query()->where('status', 'ATIVO')->count());
    }

    public function test_ativar_exige_rascunho(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();

        $this->postJson('/api/v1/empresa/setup-fiscal/ativar')
            ->assertStatus(422);
    }

    public function test_ativar_ipi_tributado_continua_bloqueado(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();

        $this->putJson('/api/v1/empresa/setup-fiscal', [
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'csosn' => '102',
            'ipi_modo' => 'tributado',
        ])->assertOk();

        $this->postJson('/api/v1/empresa/setup-fiscal/ativar')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ipi_modo']);
    }

    private function loginAdmin(): void
    {
        $user = User::query()->create([
            'name' => 'Admin Setup',
            'email' => 'setup-admin@test.local',
            'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(),
            'role_id' => Role::query()->where('codigo', 'ADMIN')->value('id'),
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
