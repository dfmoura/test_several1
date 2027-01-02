<?php

namespace Tests\Feature;

use App\Models\LicencaFatura;
use App\Models\Role;
use App\Models\User;
use App\Services\Cobranca\FakeInterCobrancaClient;
use App\Services\Licenca\LicencaInterIntegracaoService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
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
            'categoria' => 'CUSTOMIZACAO',
        ])
            ->assertCreated()
            ->assertJsonPath('verba.categoria', 'CUSTOMIZACAO');

        $resumo = $this->spaGet('/api/v1/plataforma/licenca')->assertOk();
        $resumo->assertJsonPath('beneficiario.cnpj', '53369941000163');
        $resumo->assertJsonStructure(['previa' => ['itens', 'total', 'cutoff'], 'cutoff', 'categorias_verba']);
        $this->assertTrue(
            collect($resumo->json('previa.itens'))->contains(
                fn ($i) => ($i['tipo'] ?? '') === 'VERBA'
                    && str_starts_with((string) ($i['descricao'] ?? ''), 'Customização · ')
            )
        );

        $this->spaPost('/api/v1/plataforma/licenca/faturas', [
            'incluir_verbas' => true,
        ])
            ->assertCreated()
            ->assertJsonPath('fatura.status', 'ABERTA');

        $fatura = LicencaFatura::query()->with('itens')->latest('id')->firstOrFail();
        $this->assertTrue($fatura->itens->contains(fn ($i) => $i->tipo === 'VERBA'));

        // Guarda: não empilhar fatura ABERTA.
        $this->spaPost('/api/v1/plataforma/licenca/faturas', ['incluir_verbas' => false])
            ->assertStatus(422);

        $this->spaPost('/api/v1/plataforma/licenca/verbas', [
            'descricao' => 'Hospedagem VM',
            'valor' => 81,
            'categoria' => 'NUVEM',
        ])->assertCreated();

        $codigo = $fatura->codigo;
        $vencimento = $fatura->vencimento?->toDateString();
        $pixAntes = (string) $fatura->pix_copia_cola;
        $totalAntes = (float) $fatura->total;

        $this->spaPost("/api/v1/plataforma/licenca/faturas/{$fatura->id}/recompor")
            ->assertOk()
            ->assertJsonPath('fatura.codigo', $codigo)
            ->assertJsonPath('fatura.status', 'ABERTA')
            ->assertJsonPath('fatura.vencimento', $vencimento);

        $recomposta = $fatura->fresh(['itens']);
        $this->assertNotNull($recomposta);
        $this->assertSame($codigo, $recomposta->codigo);
        $this->assertSame(1, LicencaFatura::query()->where('status', LicencaFatura::STATUS_ABERTA)->count());
        $this->assertEqualsWithDelta($totalAntes + 81, (float) $recomposta->total, 0.001);
        $this->assertTrue($recomposta->itens->contains(
            fn ($i) => $i->tipo === 'VERBA' && str_contains((string) $i->descricao, 'Hospedagem VM')
        ));
        $this->assertTrue($recomposta->itens->contains(
            fn ($i) => $i->tipo === 'VERBA' && str_contains((string) $i->descricao, '50 funcionalidades')
        ));
        $this->assertNotSame($pixAntes, (string) $recomposta->pix_copia_cola);
        $this->assertFalse(
            (bool) \App\Models\LicencaVerba::query()->where('descricao', 'like', '%Hospedagem VM%')->value('pendente')
        );

        $this->spaPost("/api/v1/plataforma/licenca/faturas/{$fatura->id}/recompor")
            ->assertStatus(422);

        $this->novoNavegador();
        $this->loginOk($admin->email);
        $this->spaGet('/api/v1/plataforma/licenca')->assertStatus(403);
    }

    public function test_plataforma_remove_verba_pendente(): void
    {
        $dono = $this->criarUsuario('dono-verba@test.local', 'PLATAFORMA');
        $this->loginOk($dono->email);

        $created = $this->spaPost('/api/v1/plataforma/licenca/verbas', [
            'descricao' => 'uso AWS',
            'valor' => 12.5,
            'categoria' => 'NUVEM',
        ])->assertCreated();

        $id = (int) $created->json('verba.id');
        $this->assertGreaterThan(0, $id);
        $this->assertStringStartsWith('Nuvem · ', (string) $created->json('verba.descricao'));

        $this->withHeaders($this->spaHeaders())
            ->deleteJson("/api/v1/plataforma/licenca/verbas/{$id}")
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertDatabaseMissing('licenca_verbas', ['id' => $id]);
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

    public function test_renovacao_na_janela_de_alerta_sem_duplicar_no_meio_do_ciclo(): void
    {
        config(['literp.licenca.enforce' => true, 'literp.licenca.alerta_dias' => 7]);
        $user = $this->criarUsuario('ciclo@test.local', 'ADMIN');
        $this->loginOk($user->email);

        $primeira = LicencaFatura::query()->firstOrFail();
        $this->spaPost('/api/v1/licenca/simular-pagamento')->assertOk();
        $this->assertSame(LicencaFatura::STATUS_PAGA, $primeira->fresh()->status);

        $cobranca = app(\App\Services\Licenca\LicencaCobrancaService::class);
        $this->assertNull($cobranca->garantirCobrancaInicial($user), 'meio do ciclo não reemite');
        $this->assertSame(1, LicencaFatura::query()->count());

        $estado = app(\App\Services\Licenca\LicencaAcessoService::class)->estado();
        $estado->forceFill([
            'ciclo_inicio' => now()->subDays(25)->toDateString(),
            'ciclo_fim' => now()->addDays(3)->toDateString(),
        ])->save();

        $nova = $cobranca->garantirCobrancaInicial($user);
        $this->assertNotNull($nova);
        $this->assertSame(LicencaFatura::STATUS_ABERTA, $nova->status);
        $this->assertSame(2, LicencaFatura::query()->count());
        $this->assertFalse((bool) $nova->inclui_implantacao, 'renovação sem implantação');

        $this->spaGet('/api/v1/licenca/status')
            ->assertOk()
            ->assertJsonPath('licenca.status', 'aviso');
    }

    public function test_ciclo_vencido_sem_fatura_aberta_bloqueia(): void
    {
        config(['literp.licenca.enforce' => true, 'literp.licenca.alerta_dias' => 7]);
        $user = $this->criarUsuario('expira@test.local', 'ADMIN');
        $this->loginOk($user->email);
        $this->spaPost('/api/v1/licenca/simular-pagamento')->assertOk();

        LicencaFatura::query()->where('status', LicencaFatura::STATUS_ABERTA)->delete();
        $estado = app(\App\Services\Licenca\LicencaAcessoService::class)->estado();
        $estado->forceFill([
            'ciclo_inicio' => now()->subDays(40)->toDateString(),
            'ciclo_fim' => now()->subDay()->toDateString(),
        ])->save();

        $this->spaGet('/api/v1/empresa')
            ->assertStatus(402)
            ->assertJsonPath('code', 'LICENCA_BLOQUEADA');
    }

    public function test_dono_salva_inter_e_webhook_libera_fatura(): void
    {
        $dono = $this->criarUsuario('dono-inter@test.local', 'PLATAFORMA');
        $this->loginOk($dono->email);

        $this->spaPost('/api/v1/plataforma/licenca/faturas', ['incluir_verbas' => false])
            ->assertCreated();

        $this->withHeaders($this->spaHeaders())->putJson('/api/v1/plataforma/licenca/inter', [
            'conta_corrente' => '12345678',
            'ambiente' => 'SANDBOX',
            'client_id' => 'cid-dono',
            'client_secret' => 'csec-dono',
            'cert_pem' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----",
            'key_pem' => "-----BEGIN PRIVATE KEY-----\nMIIE\n-----END PRIVATE KEY-----",
            'webhook_secret' => 'segredo-dono-licenca',
            'ativo' => true,
        ])
            ->assertOk()
            ->assertJsonPath('inter.configurado', true)
            ->assertJsonPath('inter.tem_cert', true)
            ->assertJsonPath('inter.tem_webhook_secret', true);

        $fatura = LicencaFatura::query()->latest('id')->firstOrFail();
        $codigo = (string) $fatura->inter_codigo_solicitacao;
        $this->assertNotSame('', $codigo);

        // Secret só do dono (INTER_WEBHOOK_SECRET vazio) — fan-out libera fatura.
        config([
            'literp.cobranca.webhook_secret' => '',
            'literp.stage' => 'local',
            'literp.licenca.cobranca_driver' => 'fake',
        ]);

        $this->withHeaders([
            'Accept' => 'application/json',
            'x-inter-webhook-secret' => 'segredo-dono-licenca',
        ])->postJson('/api/v1/webhooks/bancarios/inter', [
            'codigoSolicitacao' => $codigo,
            'situacao' => 'RECEBIDO',
            'pago' => true,
        ])
            ->assertOk()
            ->assertJsonPath('ok', true);

        $this->assertSame(LicencaFatura::STATUS_PAGA, $fatura->fresh()->status);
    }

    public function test_testar_oauth_inter_dono_com_http_fake(): void
    {
        $dono = $this->criarUsuario('dono-oauth@test.local', 'PLATAFORMA');
        app(LicencaInterIntegracaoService::class)->salvar([
            'conta_corrente' => '87654321',
            'ambiente' => 'SANDBOX',
            'client_id' => 'cid-oauth',
            'client_secret' => 'csec-oauth',
            'cert_pem' => "-----BEGIN CERTIFICATE-----\nABC\n-----END CERTIFICATE-----",
            'key_pem' => "-----BEGIN PRIVATE KEY-----\nDEF\n-----END PRIVATE KEY-----",
            'ativo' => true,
        ]);

        Http::fake([
            '*/oauth/v2/token' => Http::response([
                'access_token' => 'tok-licenca-teste',
                'expires_in' => 3600,
                'token_type' => 'Bearer',
            ], 200),
        ]);

        $this->loginOk($dono->email);
        $this->spaPost('/api/v1/plataforma/licenca/inter/testar')
            ->assertOk()
            ->assertJsonPath('ok', true)
            ->assertJsonPath('teste.ambiente', 'SANDBOX');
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
