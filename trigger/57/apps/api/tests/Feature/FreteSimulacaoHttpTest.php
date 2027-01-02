<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Role;
use App\Models\User;
use App\Models\Venda;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FreteSimulacaoHttpTest extends TestCase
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
            'literp.frete.driver' => 'fake',
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);
        $this->seed(RbacSeeder::class);
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab Ltda',
            'cep' => '38400440',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'ativa' => true,
        ]);
    }

    public function test_simular_sem_login_recusa(): void
    {
        $this->postJson('/api/v1/frete/simular', [
            'destino_cep' => '20040002',
            'n_rolos' => 1,
        ])->assertUnauthorized();
    }

    public function test_simular_autenticado_nao_cria_venda(): void
    {
        $this->loginAdmin();

        $this->postJson('/api/v1/frete/simular', [
            'destino_cep' => '20040-002',
            'n_rolos' => 1,
        ])
            ->assertOk()
            ->assertJsonPath('simulacao', true)
            ->assertJsonPath('destino_cep', '20040002')
            ->assertJsonPath('n_rolos', 1)
            ->assertJsonStructure(['opcoes', 'origem_cep', 'destino_cep', 'rolo']);

        $this->assertSame(0, Venda::query()->count());
    }

    public function test_cotar_venda_continua_exigindo_parceiro(): void
    {
        $this->loginAdmin();

        $this->postJson('/api/v1/frete/cotar', [
            'n_rolos' => 1,
        ])->assertStatus(422);
    }

    private function loginAdmin(): void
    {
        $user = User::query()->create([
            'name' => 'Admin Frete',
            'email' => 'admin-frete-sim@test.local',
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
