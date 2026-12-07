<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Auth\SessaoAcessoService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class SessaoAcessoTest extends TestCase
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
            'literp.auth.max_usuarios_simultaneos' => 2,
            'literp.auth.mfa_required' => false,
            'literp.licenca.enforce' => false,
            'literp.sod_enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);

        $this->seed(RbacSeeder::class);
    }

    public function test_politica_canonica_um_assento_e_trinta_minutos(): void
    {
        config([
            'literp.auth.idle_minutes' => 30,
            'literp.auth.max_usuarios_simultaneos' => 1,
        ]);

        $svc = app(SessaoAcessoService::class);
        $this->assertSame(30, $svc->idleMinutes());
        $this->assertSame(1, $svc->maxUsuariosSimultaneos());
    }

    public function test_segundo_login_do_mesmo_usuario_e_recusado_enquanto_houver_sessao(): void
    {
        $user = $this->criarUsuario('ana@test.local');

        $this->loginOk($user->email)->assertJsonPath('user.email', $user->email);
        $this->spaGet('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email', $user->email);

        $this->novoNavegador();

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'SESSAO_OCUPADA')
            ->assertJsonPath('pode_encerrar_anterior', true);
    }

    public function test_encerrar_sessao_anterior_entra_e_invalida_a_orfa(): void
    {
        $user = $this->criarUsuario('bruno@test.local');

        $this->loginOk($user->email);
        $claimAntigo = $user->fresh()->sessao_id;
        $this->assertNotNull($claimAntigo);

        $this->novoNavegador();

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
            'encerrar_sessao_anterior' => true,
        ])->assertOk();

        $user->refresh();
        $this->assertNotNull($user->sessao_id);
        $this->assertNotSame($claimAntigo, $user->sessao_id);

        $this->spaGet('/api/v1/auth/me')->assertOk()->assertJsonPath('user.email', $user->email);
    }

    public function test_teto_de_usuarios_simultaneos_diferentes(): void
    {
        $a = $this->criarUsuario('a@test.local');
        $b = $this->criarUsuario('b@test.local');
        $c = $this->criarUsuario('c@test.local');

        $this->loginOk($a->email);
        $this->novoNavegador();
        $this->loginOk($b->email);
        $this->novoNavegador();

        $this->spaPost('/api/v1/auth/login', [
            'email' => $c->email,
            'password' => 'SenhaForte1',
        ])
            ->assertStatus(409)
            ->assertJsonPath('code', 'SESSOES_LIMITE')
            ->assertJsonPath('pode_encerrar_anterior', false);

        app(SessaoAcessoService::class)->encerrarSessoes($a->fresh());

        $this->loginOk($c->email)->assertJsonPath('user.email', $c->email);
    }

    public function test_inatividade_encerra_a_sessao_e_libera_o_assento(): void
    {
        $a = $this->criarUsuario('idle-a@test.local');
        $b = $this->criarUsuario('idle-b@test.local');
        $c = $this->criarUsuario('idle-c@test.local');

        $this->loginOk($a->email);
        $this->spaGet('/api/v1/auth/me')->assertOk();
        $this->novoNavegador();
        $this->loginOk($b->email);
        $this->novoNavegador();

        $this->travel(31)->minutes();

        $this->loginOk($c->email)->assertJsonPath('user.email', $c->email);
    }

    public function test_ping_renova_presenca_e_adianta_idle(): void
    {
        $user = $this->criarUsuario('ping@test.local');
        $this->loginOk($user->email);

        $this->spaPost('/api/v1/auth/ping')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('sessao.idle_minutes', 30)
            ->assertJsonPath('sessao.max_usuarios_simultaneos', 2);

        $this->travel(25)->minutes();
        $this->spaPost('/api/v1/auth/ping')->assertOk();

        $this->travel(25)->minutes();
        $this->spaGet('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonPath('sessao.idle_minutes', 30);
    }

    public function test_request_apos_idle_sem_ping_retorna_401(): void
    {
        $user = $this->criarUsuario('idle-401@test.local');
        $this->loginOk($user->email);
        $this->spaGet('/api/v1/auth/me')->assertOk();

        $this->travel(31)->minutes();

        $this->spaGet('/api/v1/auth/me')
            ->assertUnauthorized()
            ->assertJsonPath('code', 'SESSAO_INATIVA');
    }

    public function test_admin_libera_sessao_orfa(): void
    {
        $admin = $this->criarUsuario('admin-sessao@test.local', 'ADMIN');
        $alvo = $this->criarUsuario('alvo@test.local');

        $this->loginOk($alvo->email);
        $this->assertTrue(app(SessaoAcessoService::class)->possuiSessaoAtiva($alvo->fresh()));
        $this->novoNavegador();

        $this->loginOk($admin->email);

        $this->spaPost('/api/v1/usuarios/'.$alvo->id.'/liberar-sessao')
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertFalse(app(SessaoAcessoService::class)->possuiSessaoAtiva($alvo->fresh()));
    }

    public function test_me_expoe_politica_de_sessao(): void
    {
        $user = $this->criarUsuario('me-politica@test.local');
        $this->loginOk($user->email);

        $this->spaGet('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('sessao.idle_minutes', 30)
            ->assertJsonPath('sessao.max_usuarios_simultaneos', 2);
    }

    private function criarUsuario(string $email, string $roleCodigo = 'LEITURA'): User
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

    /**
     * @param  array<string, mixed>  $data
     */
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

    /**
     * @param  array<string, string>  $extra
     * @return array<string, string>
     */
    private function spaHeaders(array $extra = []): array
    {
        return array_merge([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost/',
            'Accept' => 'application/json',
        ], $extra);
    }
}
