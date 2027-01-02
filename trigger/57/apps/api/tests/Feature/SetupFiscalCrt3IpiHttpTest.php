<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Role;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class SetupFiscalCrt3IpiHttpTest extends TestCase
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
            'sanctum.stateful' => ['localhost', '127.0.0.1', 'localhost:8057'],
        ]);
        $this->seed(RbacSeeder::class);
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Lab RN Ltda',
            'crt' => 3,
            'ie' => '123',
            'cep' => '38400440',
            'logradouro' => 'Rua A',
            'municipio' => 'Uberlandia',
            'municipio_ibge' => '3170206',
            'uf' => 'MG',
            'email' => 'fiscal@example.test',
            'telefone' => '3499999999',
            'serie_nfe_default' => 1,
            'ativa' => true,
        ]);
    }

    public function test_crt3_sem_ipi_nao_ativa_e_com_ipi_nt_ativa(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')
            ->assertOk()
            ->assertJsonPath('diagnostico.apto', false);

        $base = [
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'icms_modo' => 'tributado',
            'cst_icms' => '00',
            'aliquota_icms_interna' => '18',
            'aliquota_icms_interestadual' => '12',
            'pis_cofins_modo' => 'nao_cumulativo',
            'cst_pis' => '01',
            'cst_cofins' => '01',
            'aliquota_pis' => '1.65',
            'aliquota_cofins' => '7.60',
            'ipi_modo' => 'nao_tributado',
        ];

        $this->putJson('/api/v1/empresa/setup-fiscal', $base)->assertOk();
        $this->postJson('/api/v1/empresa/setup-fiscal/ativar')
            ->assertStatus(422);

        $this->putJson('/api/v1/empresa/setup-fiscal', array_merge($base, [
            'cst_ipi' => '53',
            'c_enq' => '999',
        ]))->assertOk();
        $this->postJson('/api/v1/empresa/setup-fiscal/ativar')
            ->assertStatus(422);

        $this->putJson('/api/v1/empresa/setup-fiscal', array_merge($base, [
            'cst_ipi' => '53',
            'c_enq' => '999',
            'cst_cbs' => '000',
            'cclass_trib' => '000001',
        ]))->assertOk();
        $this->postJson('/api/v1/empresa/setup-fiscal/ativar')
            ->assertOk()
            ->assertJsonPath('vigente.cst_ipi', '53')
            ->assertJsonPath('vigente.c_enq', '999')
            ->assertJsonPath('diagnostico.apto', true)
            ->assertJsonPath('previa_saida.interna.incluir_ipi', true)
            ->assertJsonPath('previa_saida.interna.cst_ipi', '53')
            ->assertJsonPath('previa_saida.interna.c_enq', '999')
            ->assertJsonPath('previa_saida.interna.cst_pis', '01')
            ->assertJsonPath('previa_saida.interna.cst_cbs', '000')
            ->assertJsonPath('previa_saida.interna.cclass_trib', '000001')
            ->assertJsonPath('previa_saida.interna.incluir_ibscbs', true)
            ->assertJsonPath('previa_saida.interna.ibs_cbs.p_cbs', '10.4000')
            ->assertJsonPath('previa_saida.interna.ibs_cbs.entra_no_total', false)
            ->assertJsonPath('aliquotas_ibs_cbs.p_uf', '0.0500');
    }

    public function test_crt3_ipi_tributado_nao_ativa(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();

        $this->putJson('/api/v1/empresa/setup-fiscal', [
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'icms_modo' => 'tributado',
            'cst_icms' => '00',
            'aliquota_icms_interna' => '18',
            'aliquota_icms_interestadual' => '12',
            'pis_cofins_modo' => 'nao_cumulativo',
            'cst_pis' => '01',
            'cst_cofins' => '01',
            'aliquota_pis' => '1.65',
            'aliquota_cofins' => '7.60',
            'ipi_modo' => 'tributado',
            'cst_ipi' => '50',
            'c_enq' => '999',
            'aliquota_ipi' => '5',
        ])->assertOk();

        $this->postJson('/api/v1/empresa/setup-fiscal/ativar')
            ->assertStatus(422)
            ->assertJsonValidationErrors(['ipi_modo']);
    }

    private function loginAdmin(): void
    {
        $user = User::query()->create([
            'name' => 'Admin Setup RN',
            'email' => 'setup-rn@test.local',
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
