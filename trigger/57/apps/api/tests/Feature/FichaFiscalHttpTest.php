<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Produto;
use App\Models\Role;
use App\Models\SetupFiscal;
use App\Models\User;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

class FichaFiscalHttpTest extends TestCase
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
            'razao_social' => 'Lab Ltda',
            'nome_fantasia' => 'Lab',
            'crt' => 4,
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

    public function test_ficha_exige_login(): void
    {
        $this->getJson('/api/v1/empresa/setup-fiscal/ficha')->assertUnauthorized();
    }

    public function test_ficha_crt4_bate_com_previa_e_nao_grava(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();
        $antes = SetupFiscal::query()->count();

        Produto::query()->create([
            'codigo' => 'PRD-00001',
            'descricao' => 'Produto setup',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'csosn' => '102',
            'cfop_saida_padrao' => '5102',
            'estoqueavel' => true,
            'ativo' => true,
        ]);

        $this->getJson('/api/v1/empresa/setup-fiscal/ficha')
            ->assertOk()
            ->assertJsonPath('emitente.crt', 4)
            ->assertJsonPath('previa_saida.interna.cfop', '5102')
            ->assertJsonPath('previa_saida.interna.csosn', '102')
            ->assertJsonPath('previa_saida.interestadual.cfop', '6102')
            ->assertJsonPath('previa_saida.interna.incluir_ibscbs', false)
            ->assertJsonPath('previa_saida.interna.incluir_simples_sn', false)
            ->assertJsonPath('ibs_cbs.entra_na_nf', false)
            ->assertJsonPath('compra.xml_soberano', true)
            ->assertJsonPath('produtos.excecoes_total', 0)
            ->assertJsonPath('setup.rascunho_pendente', false)
            ->assertJsonMissingPath('a1.arquivo_nome')
            ->assertJsonMissingPath('a1.serial')
            ->assertJsonMissingPath('a1.fingerprint_sha256');

        $this->assertSame($antes, SetupFiscal::query()->count());
        $this->assertSame(1, SetupFiscal::query()->where('status', 'ATIVO')->count());
    }

    public function test_rascunho_nao_altera_foto_da_ficha(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();

        $this->putJson('/api/v1/empresa/setup-fiscal', [
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'csosn' => '103',
        ])->assertOk();

        $this->getJson('/api/v1/empresa/setup-fiscal/ficha')
            ->assertOk()
            ->assertJsonPath('setup.rascunho_pendente', true)
            ->assertJsonPath('previa_saida.interna.csosn', '102')
            ->assertJsonPath('previa_saida.rascunho_pendente', true);
    }

    public function test_sku_com_csosn_diferente_aparece_como_excecao(): void
    {
        $this->loginAdmin();
        $this->getJson('/api/v1/empresa/setup-fiscal')->assertOk();

        Produto::query()->create([
            'codigo' => 'PRD-EXC',
            'descricao' => 'Excecao',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'csosn' => '400',
            'estoqueavel' => true,
            'ativo' => true,
        ]);

        $this->getJson('/api/v1/empresa/setup-fiscal/ficha')
            ->assertOk()
            ->assertJsonPath('produtos.excecoes_total', 1)
            ->assertJsonPath('produtos.excecoes.0.codigo', 'PRD-EXC');
    }

    private function loginAdmin(): void
    {
        $user = User::query()->create([
            'name' => 'Admin Ficha',
            'email' => 'ficha-admin@test.local',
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
