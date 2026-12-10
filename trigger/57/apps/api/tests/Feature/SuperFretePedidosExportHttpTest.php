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

class SuperFretePedidosExportHttpTest extends TestCase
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
            'literp.auth.mfa_required' => false,
            'literp.licenca.enforce' => false,
            'literp.frete.driver' => 'fake',
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);

        $this->seed(RbacSeeder::class);
    }

    public function test_admin_baixa_txt_com_destinatario(): void
    {
        $role = Role::query()->where('codigo', 'ADMIN')->firstOrFail();
        $user = User::query()->create([
            'name' => 'Admin SF',
            'email' => 'admin-sf-export@test.local',
            'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(),
            'role_id' => $role->id,
        ]);

        $login = $this->withHeaders([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost/',
            'Accept' => 'application/json',
        ])->postJson('/api/v1/auth/login', [
            'email' => $user->email,
            'password' => 'SenhaForte1',
        ])->assertOk();

        $cookieName = (string) config('session.cookie');
        $cookie = $login->getCookie($cookieName);
        $this->assertNotNull($cookie);
        $this->withCookie($cookieName, (string) $cookie->getValue());

        /** @var TestResponse $res */
        $res = $this->withHeaders([
            'Origin' => 'http://localhost',
            'Referer' => 'http://localhost/',
            'Accept' => 'text/plain',
        ])->get('/api/v1/empresa/integracoes/superfrete/pedidos.txt');

        $res->assertOk();
        $this->assertStringContainsString('text/plain', (string) $res->headers->get('Content-Type'));
        $body = (string) $res->getContent();
        $this->assertStringContainsString('to_name', $body);
        $this->assertStringContainsString('Cliente Fake', $body);
        $this->assertGreaterThan(0, (int) $res->headers->get('X-Total-Count'));
    }
}
