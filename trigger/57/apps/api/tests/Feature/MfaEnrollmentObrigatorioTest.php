<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use App\Services\Auth\MfaService;
use App\Services\Auth\TotpService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

class MfaEnrollmentObrigatorioTest extends TestCase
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
            'literp.sod_enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);

        $this->seed(RbacSeeder::class);
    }

    public function test_lab_sem_flag_permite_login_legado_sem_mfa(): void
    {
        $user = $this->criarUsuario('legado@test.local');

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])
            ->assertOk()
            ->assertJsonPath('mfa_required', false)
            ->assertJsonPath('mfa_enrollment_required', false)
            ->assertJsonPath('user.email', $user->email);

        $this->spaGet('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_flag_on_sem_mfa_exige_enrollment_e_nao_abre_sessao(): void
    {
        config(['literp.auth.mfa_required' => true]);
        $user = $this->criarUsuario('enroll@test.local');

        $login = $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])
            ->assertOk()
            ->assertJsonPath('mfa_enrollment_required', true);

        $this->assertArrayNotHasKey('user', $login->json());

        $this->spaGet('/api/v1/auth/me')->assertJsonPath('user', null);
    }

    public function test_enrollment_completa_login_e_ativa_mfa(): void
    {
        config(['literp.auth.mfa_required' => true]);
        $user = $this->criarUsuario('novo@test.local');
        $totp = app(TotpService::class);

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])
            ->assertOk()
            ->assertJsonPath('mfa_enrollment_required', true);

        $setup = $this->spaPost('/api/v1/auth/mfa/enroll/setup')
            ->assertOk()
            ->assertJsonStructure(['secret', 'otpauth_uri']);

        $secret = (string) $setup->json('secret');
        $code = $totp->code($secret);

        $confirm = $this->spaPost('/api/v1/auth/mfa/enroll/confirm', [
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('user.email', $user->email)
            ->assertJsonPath('user.mfa_enabled', true)
            ->assertJsonStructure(['recovery_codes']);

        $this->assertNotEmpty($confirm->json('recovery_codes'));

        $user->refresh();
        $this->assertTrue(app(MfaService::class)->isEnabled($user));

        $this->spaGet('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonPath('user.mfa_enabled', true);
    }

    public function test_flag_on_com_mfa_segue_challenge_normal(): void
    {
        config(['literp.auth.mfa_required' => true]);
        $user = $this->criarUsuario('ja-tem@test.local');
        $totp = app(TotpService::class);
        $mfa = app(MfaService::class);

        $setup = $mfa->beginSetup($user);
        $mfa->confirmSetup($user, $totp->code($setup['secret']));
        $user->refresh();

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])
            ->assertOk()
            ->assertJsonPath('mfa_required', true)
            ->assertJsonPath('mfa_enrollment_required', false);

        $code = $totp->code($mfa->plainSecret($user) ?? '');

        $this->spaPost('/api/v1/auth/mfa/challenge', [
            'code' => $code,
        ])
            ->assertOk()
            ->assertJsonPath('user.email', $user->email);
    }

    public function test_disable_bloqueado_quando_mfa_obrigatorio(): void
    {
        config(['literp.auth.mfa_required' => true]);
        $user = $this->criarUsuario('lock@test.local');
        $totp = app(TotpService::class);
        $mfa = app(MfaService::class);

        $setup = $mfa->beginSetup($user);
        $mfa->confirmSetup($user, $totp->code($setup['secret']));
        $user->refresh();

        $this->spaPost('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])->assertJsonPath('mfa_required', true);

        $this->spaPost('/api/v1/auth/mfa/challenge', [
            'code' => $totp->code($mfa->plainSecret($user) ?? ''),
        ])->assertOk();

        $this->spaPost('/api/v1/auth/mfa/disable', [
            'password' => 'SenhaForte1',
            'code' => $totp->code($mfa->plainSecret($user->fresh()) ?? ''),
        ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['mfa']);

        $this->assertTrue($mfa->isEnabled($user->fresh()));
    }

    private function criarUsuario(string $email): User
    {
        $role = Role::query()->where('codigo', 'ADMIN')->firstOrFail();

        return User::query()->create([
            'name' => $email,
            'email' => $email,
            'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(),
            'role_id' => $role->id,
        ]);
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
