<?php

namespace Tests\Feature;

use App\Models\LicencaFatura;
use App\Models\Role;
use App\Models\User;
use App\Services\Cobranca\FakeInterCobrancaClient;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class LicencaInstalacaoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withCredentials();
        $this->withoutMiddleware([
            ThrottleRequests::class,
            ValidateCsrfToken::class,
        ]);

        config([
            'literp.auth.idle_minutes' => 30,
            'literp.auth.max_usuarios_simultaneos' => 5,
            'literp.auth.mfa_required' => false,
            'literp.licenca.enforce' => false,
            'literp.licenca.cobranca_driver' => 'fake',
            'literp.sod_enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);

        FakeInterCobrancaClient::reset();
        $this->seed(RbacSeeder::class);
    }

    public function test_lab_sem_enforce_login_normal(): void
    {
        $user = $this->criarUsuario('ops@test.local', 'ADMIN');

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])
            ->assertOk()
            ->assertJsonPath('licenca.status', 'desligado')
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_enforce_gera_primeira_fatura_com_discriminacao(): void
    {
        config(['literp.licenca.enforce' => true]);
        $user = $this->criarUsuario('ops2@test.local', 'ADMIN');

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])->assertOk();

        $fatura = LicencaFatura::query()->with('itens')->first();
        $this->assertNotNull($fatura);
        $tipos = $fatura->itens->pluck('tipo')->all();
        $this->assertContains('MENSALIDADE', $tipos);
        $this->assertContains('IMPLANTACAO', $tipos);
        $this->assertSame('700.00', number_format((float) $fatura->total, 2, '.', ''));
    }

    public function test_aviso_e_bloqueio_por_vencimento(): void
    {
        config(['literp.licenca.enforce' => true, 'literp.licenca.alerta_dias' => 7]);
        $user = $this->criarUsuario('ops3@test.local', 'ADMIN');
        $this->loginOk($user->email);

        $fatura = LicencaFatura::query()->firstOrFail();
        $fatura->forceFill(['vencimento' => now()->addDays(3)->toDateString()])->save();

        $this->spaGet('/api/v1/licenca/status')
            ->assertOk()
            ->assertJsonPath('licenca.status', 'aviso');

        $fatura->forceFill(['vencimento' => now()->subDay()->toDateString()])->save();

        $this->spaGet('/api/v1/empresa')
            ->assertStatus(402)
            ->assertJsonPath('code', 'LICENCA_BLOQUEADA');

        $this->spaGet('/api/v1/licenca/fatura')->assertOk();
    }

    public function test_plataforma_emite_verba_e_admin_nao_acessa_console(): void
    {
        $dono = $this->criarUsuario('dono@test.local', 'PLATAFORMA');
        $admin = $this->criarUsuario('adm@test.local', 'ADMIN');

        $this->loginOk($dono->email);
        $this->spaPost('/api/v1/plataforma/licenca/verbas', [
            'descricao' => '50 funcionalidades',
            'valor' => 50,
        ])->assertCreated();

        $this->spaPost('/api/v1/plataforma/licenca/faturas', [
            'incluir_verbas' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('fatura.status', 'ABERTA');

        $fatura = LicencaFatura::query()->with('itens')->latest('id')->firstOrFail();
        $this->assertTrue($fatura->itens->contains(fn ($i) => $i->tipo === 'VERBA'));

        $this->novoNavegador();
        $this->loginOk($admin->email);
        $this->spaGet('/api/v1/plataforma/licenca')->assertStatus(403);
    }

    public function test_simular_pagamento_libera(): void
    {
        config(['literp.licenca.enforce' => true]);
        $user = $this->criarUsuario('pay@test.local', 'ADMIN');
        $this->loginOk($user->email);

        $fatura = LicencaFatura::query()->firstOrFail();
        $fatura->forceFill(['vencimento' => now()->subDay()->toDateString()])->save();

        $this->spaGet('/api/v1/empresa')->assertStatus(402);

        $this->spaPost('/api/v1/licenca/simular-pagamento')->assertOk();

        $this->assertSame(LicencaFatura::STATUS_PAGA, $fatura->fresh()->status);
        $this->spaGet('/api/v1/licenca/status')->assertJsonPath('licenca.status', 'ok');
    }

    private function criarUsuario(string $email, string $roleCodigo): User
    {
        $role = Role::query()->where('codigo', $roleCodigo)->firstOrFail();

        return User::query()->create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(),
            'role_id' => $role->id,
        ]);
    }

    private function loginOk(string $email): TestResponse
    {
        $res = $this->spaPost('/api/v1/auth/login', [
            'email' => $email,
            'password' => 'SenhaForte1',
        ])->assertOk();
        $this->capturarCookieSessao($res);

        return $res;
    }

    /** @param  array<string, mixed>  $data */
    private function spaPost(string $uri, array $data = []): TestResponse
    {
        $res = $this->withHeaders($this->spaHeaders())->postJson($uri, $data);
        $this->capturarCookieSessao($res);

        return $res;
    }

    private function spaGet(string $uri): TestResponse
    {
        $res = $this->withHeaders($this->spaHeaders())->getJson($uri);
        $this->capturarCookieSessao($res);

        return $res;
    }

    private function capturarCookieSessao(TestResponse $response): void
    {
        $name = (string) config('session.cookie');
        $cookie = $response->getCookie($name);
        if ($cookie !== null) {
            $this->withCookie($name, (string) $cookie->getValue());
        }
    }

    private function novoNavegador(): void
    {
        $this->flushSession();
        auth()->forgetGuards();
        $ref = new \ReflectionProperty($this, 'defaultCookies');
        $ref->setValue($this, []);
    }

    /** @return array<string, string> */
    private function spaHeaders(array $extra = []): array
    {
        return array_merge([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost/',
            'Accept' => 'application/json',
        ], $extra);
    }
}
