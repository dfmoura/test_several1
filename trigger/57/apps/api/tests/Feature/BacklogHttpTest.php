<?php

namespace Tests\Feature;

use App\Models\BacklogItem;
use App\Models\Role;
use App\Models\User;
use App\Services\Backlog\BacklogService;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Backlog só leitura na API; RBAC e série de tempo. */
class BacklogHttpTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withCredentials();
        $this->withoutMiddleware([ThrottleRequests::class, ValidateCsrfToken::class]);
        config([
            'literp.auth.mfa_required' => false,
            'literp.auth.max_usuarios_simultaneos' => 4,
            'literp.licenca.enforce' => false,
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);
        $this->seed(RbacSeeder::class);

        $this->admin = User::query()->create([
            'name' => 'Admin', 'email' => 'admin-backlog@test.local', 'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(), 'role_id' => Role::query()->where('codigo', 'ADMIN')->value('id'),
        ]);
        $this->login($this->admin);
    }

    public function test_admin_consulta_lista_e_serie(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-01 10:00:00', 'America/Sao_Paulo'));
        $svc = app(BacklogService::class);
        $aberto = $svc->registrar('Primeira demanda');
        Carbon::setTestNow(Carbon::parse('2027-01-01 12:30:00', 'America/Sao_Paulo'));
        $svc->concluir($aberto['codigo'], 'Demanda fechada no ensaio da lista.');
        $svc->registrar('Ainda aberta');

        $this->getJson('/api/v1/backlog')
            ->assertOk()
            ->assertJsonPath('resumo.total', 2)
            ->assertJsonPath('resumo.abertos', 1)
            ->assertJsonPath('resumo.concluidos', 1)
            ->assertJsonPath('itens.0.situacao', 'ABERTO')
            ->assertJsonPath('itens.1.situacao', 'CONCLUIDO')
            ->assertJsonPath('itens.1.tempo_segundos', 9000)
            ->assertJsonPath('itens.1.tempo_rotulo', '2 h 30 min')
            ->assertJsonPath('itens.1.observacao_conclusao', 'Demanda fechada no ensaio da lista.');

        $this->getJson('/api/v1/backlog?situacao=abertos')
            ->assertOk()
            ->assertJsonPath('resumo.total', 1)
            ->assertJsonPath('itens.0.demanda', 'Ainda aberta');

        $this->getJson('/api/v1/backlog/serie?agrupar=diario&de=2027-01-01&ate=2027-01-01')
            ->assertOk()
            ->assertJsonPath('totais.concluidas', 1)
            ->assertJsonPath('totais.tempo_segundos', 9000)
            ->assertJsonPath('totais.abertos', 1)
            ->assertJsonPath('serie.0.periodo', '2027-01-01')
            ->assertJsonPath('serie.0.concluidas', 1);
    }

    public function test_api_nao_aceita_escrita(): void
    {
        $this->postJson('/api/v1/backlog', ['demanda' => 'Não pode'])->assertStatus(405);
        $this->putJson('/api/v1/backlog', ['demanda' => 'Não pode'])->assertStatus(405);
        $this->deleteJson('/api/v1/backlog')->assertStatus(405);
    }

    public function test_leitura_nao_consulta_backlog(): void
    {
        $leitura = User::query()->create([
            'name' => 'Leitura', 'email' => 'leitura-backlog@test.local', 'password' => Hash::make('SenhaForte1'),
            'email_verified_at' => now(), 'role_id' => Role::query()->where('codigo', 'LEITURA')->value('id'),
        ]);
        $this->login($leitura);

        $this->getJson('/api/v1/backlog')->assertForbidden();
        $this->getJson('/api/v1/backlog/serie')->assertForbidden();
    }

    public function test_periodo_invertido_e_rejeitado(): void
    {
        $this->getJson('/api/v1/backlog/serie?de=2027-01-10&ate=2027-01-01')
            ->assertStatus(422)
            ->assertJsonValidationErrors('ate');
    }

    public function test_me_admin_inclui_backlog_ler(): void
    {
        $this->getJson('/api/v1/auth/me')
            ->assertOk()
            ->assertJsonFragment(['backlog.ler']);
    }

    public function test_item_persistido_sem_empresa_id(): void
    {
        app(BacklogService::class)->registrar('Sem empresa_id');
        $this->assertTrue(
            BacklogItem::query()->where('demanda', 'Sem empresa_id')->exists()
        );
        $this->assertFalse(
            \Illuminate\Support\Facades\Schema::hasColumn('backlog_itens', 'empresa_id')
        );
    }

    private function login(User $user): void
    {
        $this->withHeaders(['Origin' => 'http://localhost', 'Referer' => 'http://localhost/', 'Accept' => 'application/json']);
        $login = $this->postJson('/api/v1/auth/login', ['email' => $user->email, 'password' => 'SenhaForte1'])->assertOk();
        $nome = (string) config('session.cookie');
        $this->withCookie($nome, (string) $login->getCookie($nome)->getValue());
    }
}
