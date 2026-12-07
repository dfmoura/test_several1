<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\User;
use App\Support\PlatformRbac;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

/**
 * Ops: anexa EMP existente ao usuário sem reabrir CNPJ.
 */
class VincularEmpresaTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Role::findOrCreate('ADMIN', 'web');
        PlatformRbac::ensure();
    }

    public function test_dry_run_nao_altera_nada(): void
    {
        [$user, $emp1, $emp2] = $this->seedCenario();

        $this->artisan('plataforma:vincular-empresa', [
            'email' => 'diogo.moura@triggerti.com',
            '--cnpj' => '58820046000137',
            '--dry-run' => true,
        ])->assertSuccessful();

        $this->assertSame(
            0,
            (int) DB::table('empresa_user')
                ->where('user_id', $user->id)
                ->where('empresa_id', $emp2->id)
                ->count()
        );
        $this->assertFalse((bool) $emp2->fresh()->venda_ativa);
        $this->assertDatabaseHas('empresa_user', [
            'user_id' => $user->id,
            'empresa_id' => $emp1->id,
        ]);
    }

    public function test_force_vincula_por_cnpj_sem_trocar_padrao(): void
    {
        [$user, $emp1, $emp2] = $this->seedCenario();

        $this->artisan('plataforma:vincular-empresa', [
            'email' => 'diogo.moura@triggerti.com',
            '--cnpj' => '58820046000137',
            '--force' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('empresa_user', [
            'user_id' => $user->id,
            'empresa_id' => $emp2->id,
            'padrao' => 0,
        ]);
        $this->assertDatabaseHas('empresa_user', [
            'user_id' => $user->id,
            'empresa_id' => $emp1->id,
            'padrao' => 1,
        ]);
        $this->assertSame($emp1->id, (int) $user->fresh()->empresa_default_id);
        $this->assertFalse((bool) $emp2->fresh()->venda_ativa);
    }

    public function test_force_com_ativar_venda_e_codigo(): void
    {
        [$user, , $emp2] = $this->seedCenario();

        $this->artisan('plataforma:vincular-empresa', [
            'email' => 'diogo.moura@triggerti.com',
            '--codigo' => 'EMP-00002',
            '--ativar-venda' => true,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertDatabaseHas('empresa_user', [
            'user_id' => $user->id,
            'empresa_id' => $emp2->id,
        ]);
        $this->assertTrue((bool) $emp2->fresh()->venda_ativa);
    }

    public function test_idempotente_se_ja_vinculado(): void
    {
        [$user, , $emp2] = $this->seedCenario();
        $user->empresas()->attach($emp2->id, ['padrao' => false]);

        $this->artisan('plataforma:vincular-empresa', [
            'email' => 'diogo.moura@triggerti.com',
            '--cnpj' => '58820046000137',
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(
            1,
            (int) DB::table('empresa_user')
                ->where('user_id', $user->id)
                ->where('empresa_id', $emp2->id)
                ->count()
        );
    }

    public function test_cnpj_inexistente_falha(): void
    {
        $this->seedCenario();

        $this->artisan('plataforma:vincular-empresa', [
            'email' => 'diogo.moura@triggerti.com',
            '--cnpj' => '00000000000191',
            '--force' => true,
        ])->assertFailed();
    }

    public function test_recusa_operador_plataforma(): void
    {
        Empresa::query()->create([
            'codigo' => 'EMP-00002',
            'cnpj' => '58820046000137',
            'razao_social' => 'UDI',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'situacao' => 'ATIVA',
        ]);
        $ops = User::query()->create([
            'codigo' => 'USR-OPS',
            'name' => 'Ops',
            'email' => 'ops@triggerti.com',
            'password' => 'secret',
            'ativo' => true,
        ]);
        $ops->syncRoles([PlatformRbac::ROLE]);

        $this->artisan('plataforma:vincular-empresa', [
            'email' => 'ops@triggerti.com',
            '--cnpj' => '58820046000137',
            '--force' => true,
        ])->assertFailed();
    }

    /**
     * @return array{0: User, 1: Empresa, 2: Empresa}
     */
    private function seedCenario(): array
    {
        $emp1 = Empresa::query()->create([
            'codigo' => 'EMP-00001',
            'cnpj' => '01423183000110',
            'razao_social' => 'RLP ETIQUETAS AUTO ADESIVOS LTDA',
            'nome_fantasia' => 'RLP',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $emp2 = Empresa::query()->create([
            'codigo' => 'EMP-00002',
            'cnpj' => '58820046000137',
            'razao_social' => 'ADESIVOS, ETIQUETAS E ROTULOS UDI LTDA',
            'nome_fantasia' => 'UDI ETIQUETAS',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'situacao' => 'ATIVA',
            'venda_ativa' => false,
            'estoque_ativo' => false,
        ]);

        $user = User::query()->create([
            'codigo' => 'USR-00002',
            'name' => 'Diogo',
            'email' => 'diogo.moura@triggerti.com',
            'password' => 'secret',
            'ativo' => true,
            'empresa_default_id' => $emp1->id,
        ]);
        $user->syncRoles(['ADMIN']);
        $user->empresas()->attach($emp1->id, ['padrao' => true]);

        return [$user, $emp1, $emp2];
    }
}
