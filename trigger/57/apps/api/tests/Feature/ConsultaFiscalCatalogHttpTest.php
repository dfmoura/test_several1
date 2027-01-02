<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class ConsultaFiscalCatalogHttpTest extends TestCase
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

    public function test_consulta_catalogos_oficiais_exige_login_e_devolve_fonte(): void
    {
        $this->getJson('/api/v1/consulta/cclass-trib?q=000001')->assertUnauthorized();

        $this->loginAdmin();

        $this->getJson('/api/v1/consulta/cst-cbs?q=000')
            ->assertOk()
            ->assertJsonPath('data.0.codigo', '000');

        $this->getJson('/api/v1/consulta/cclass-trib?q=000001')
            ->assertOk()
            ->assertJsonPath('data.0.codigo', '000001')
            ->assertJsonPath('data.0.ind_nfe', true);

        $this->getJson('/api/v1/consulta/cst-ipi?tipo=SAIDA&modo=nao_tributado&q=53')
            ->assertOk()
            ->assertJsonPath('data.0.codigo', '53');

        $this->getJson('/api/v1/consulta/c-enq?cst_ipi=53&q=999')
            ->assertOk()
            ->assertJsonPath('data.0.codigo', '999');
    }

    private function loginAdmin(): void
    {
        $user = User::query()->create([
            'name' => 'Admin Catalogo',
            'email' => 'catalogo-admin@test.local',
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
