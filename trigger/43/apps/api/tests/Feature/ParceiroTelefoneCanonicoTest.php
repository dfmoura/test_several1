<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class ParceiroTelefoneCanonicoTest extends TestCase
{
    use RefreshDatabase;

    public function test_grava_fixo_da_receita_sem_zero_de_tronco(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-TEL1',
            'razao_social' => 'Empresa Telefone',
            'nome_fantasia' => 'Telefone',
            'cnpj' => '11222333000181',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        foreach (['parceiro.ler', 'parceiro.escrever'] as $perm) {
            Permission::findOrCreate($perm, 'web');
        }

        $user = User::query()->create([
            'codigo' => 'USR-TEL01',
            'name' => 'Admin Telefone',
            'email' => 'telefone@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $empresa->id,
        ]);
        $user->givePermissionTo(['parceiro.ler', 'parceiro.escrever']);
        $user->empresas()->attach([$empresa->id]);
        Sanctum::actingAs($user);

        $res = $this->withHeader('X-Empresa-Id', (string) $empresa->id)
            ->postJson('/api/v1/parceiros', [
                'razao_social' => 'CVA Telefone Fixo',
                'tipo_pessoa' => 'PJ',
                'papel_fornecedor' => true,
                'telefone' => '01938013437',
                'whatsapp' => '5534999999999',
                'contatos' => [[
                    'nome' => 'Compras',
                    'telefone' => '(19) 3801-3437',
                    'whatsapp' => '34999999999',
                    'principal' => true,
                ]],
            ])
            ->assertCreated();

        $this->assertSame('1938013437', $res->json('data.telefone'));
        $this->assertSame('34999999999', $res->json('data.whatsapp'));
        $this->assertSame('1938013437', $res->json('data.contatos.0.telefone'));
    }
}
