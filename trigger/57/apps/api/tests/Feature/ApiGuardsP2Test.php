<?php

namespace Tests\Feature;

use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/**
 * Guardas P2: correlation-id, 403 JSON, paginação, painel/resumo.
 */
class ApiGuardsP2Test extends TestCase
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
            'literp.sod_enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);

        $this->seed(RbacSeeder::class);
    }

    public function test_health_propaga_correlation_id(): void
    {
        $id = 'corr-test-abc-123';

        $res = $this->withHeaders($this->spaHeaders([
            'X-Request-Id' => $id,
        ]))->getJson('/api/v1/health');

        $res->assertOk();
        $this->assertSame($id, $res->headers->get('X-Request-Id'));
    }

    public function test_health_gera_correlation_id_quando_ausente(): void
    {
        $res = $this->withHeaders($this->spaHeaders())->getJson('/api/v1/health');

        $res->assertOk();
        $cid = $res->headers->get('X-Request-Id');
        $this->assertNotEmpty($cid);
        $this->assertTrue(strlen((string) $cid) >= 8);
    }

    public function test_403_json_padronizado_com_code_forbidden(): void
    {
        $user = $this->criarUsuario('leitura-403@test.local', 'LEITURA');
        $this->loginOk($user->email);

        // LEITURA não tem estoque.escrever
        $this->spaPost('/api/v1/estoque/ajustes', [
            'produto_id' => 1,
            'qtde' => 1,
            'motivo' => 'teste',
        ])
            ->assertStatus(403)
            ->assertJsonPath('code', 'FORBIDDEN')
            ->assertJsonStructure(['message', 'code', 'correlation_id']);
    }

    public function test_listagens_expoem_meta_de_paginacao(): void
    {
        $user = $this->criarUsuario('admin-pg@test.local', 'ADMIN');
        $this->loginOk($user->email);

        $this->spaGet('/api/v1/vendas?page=1&per_page=10')
            ->assertOk()
            ->assertJsonStructure([
                'vendas',
                'meta' => ['page', 'per_page', 'total', 'last_page'],
            ])
            ->assertJsonPath('meta.page', 1)
            ->assertJsonPath('meta.per_page', 10);

        $this->spaGet('/api/v1/entradas?page=1&per_page=5')
            ->assertOk()
            ->assertJsonStructure(['documentos', 'meta' => ['page', 'per_page', 'total', 'last_page']]);

        $this->spaGet('/api/v1/faturamentos?page=1&per_page=5')
            ->assertOk()
            ->assertJsonStructure(['faturamentos', 'meta' => ['page', 'per_page', 'total', 'last_page']]);

        $this->spaGet('/api/v1/titulos?page=1&per_page=5')
            ->assertOk()
            ->assertJsonStructure(['titulos', 'meta' => ['page', 'per_page', 'total', 'last_page']]);
    }

    public function test_painel_resumo_um_round_trip(): void
    {
        $user = $this->criarUsuario('admin-painel@test.local', 'ADMIN');
        $this->loginOk($user->email);

        $this->spaGet('/api/v1/painel/resumo')
            ->assertOk()
            ->assertJsonStructure([
                'health' => ['status'],
                'snap' => [
                    'na_caixa',
                    'vendas',
                    'has_entradas',
                    'has_vendas',
                ],
            ]);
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
