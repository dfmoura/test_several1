<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Produto;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Ficha fiscal só leitura — foto do resolver, isolamento EMP, sem inventar alíquota.
 */
class FichaFiscalTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('empresas.gerir', 'web');
        Permission::findOrCreate('faturamento.ler', 'web');

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-FICHA-FIS',
            'razao_social' => 'Ficha Fiscal LTDA',
            'nome_fantasia' => 'Ficha',
            'cnpj' => '01423183000110',
            'regime' => 'LUCRO_REAL',
            'crt' => 3,
            'uf' => 'MG',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $this->admin = User::query()->create([
            'codigo' => 'USR-FICHA-FIS',
            'name' => 'Admin Ficha',
            'email' => 'ficha-fis@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->admin->givePermissionTo('empresas.gerir');
        $this->admin->empresas()->attach([$this->empresa->id]);
    }

    public function test_ficha_crt3_usa_resolver_e_esconde_perfil_de_outro_crt(): void
    {
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'VENDA_PA',
                'cst_icms' => '00',
                'p_icms' => '18',
                'cst_pis' => '01',
                'p_pis' => '1.65',
                'cst_cofins' => '01',
                'p_cofins' => '7.6',
                'cst_ipi' => '53',
                'c_enq' => '999',
                'p_ipi' => '0',
                'cfop_interno' => '5101',
                'cfop_interestadual' => '6101',
                'nat_op' => 'VENDA DE PRODUCAO DO ESTABELECIMENTO',
            ])
            ->assertOk();

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'VENDA_REV',
                'cst_icms' => '00',
                'p_icms' => '18',
                'cst_pis' => '01',
                'p_pis' => '1.65',
                'cst_cofins' => '01',
                'p_cofins' => '7.6',
                'cst_ipi' => '53',
                'c_enq' => '999',
                'p_ipi' => '0',
            ])
            ->assertOk();

        $res = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/ficha')
            ->assertOk()
            ->assertJsonPath('data.emitente.id', $this->empresa->id)
            ->assertJsonPath('data.emitente.crt', 3)
            ->assertJsonPath('data.usa_fallback_defaults', false)
            ->assertJsonPath('data.ibs_cbs.entra_vnf', false)
            ->assertJsonPath('data.compra.xml_soberano', true)
            ->assertJsonPath('data.compra.recalcula', false)
            ->assertJsonPath('data.ncm.venda.efeito', 'Bloqueia NF-e de venda')
            ->assertJsonPath('data.ncm.cadastro.svc.ncm_exigido', false)
            ->assertJsonPath('data.limites.0.situacao', 'Não calculados neste setup')
            ->assertJsonFragment(['item' => 'Amolação de faca'])
            ->assertJsonMissingPath('data.veredito');

        $emissao = collect($res->json('data.emissao'));
        $paInterna = $emissao->first(
            fn (array $l) => $l['finalidade'] === 'VENDA_PA' && $l['destino'] === 'mesma_uf',
        );
        $revOutra = $emissao->first(
            fn (array $l) => $l['finalidade'] === 'VENDA_REV' && $l['destino'] === 'outra_uf',
        );

        $remessaOutra = $emissao->first(
            fn (array $l) => $l['finalidade'] === 'REMESSA_CONSERTO' && $l['destino'] === 'outra_uf',
        );
        $this->assertSame('6915', $remessaOutra['cfop']);
        $this->assertSame('pendente', $remessaOutra['fonte']);

        $this->assertSame('perfil', $paInterna['fonte']);
        $this->assertSame('5101', $paInterna['cfop']);
        $this->assertSame('00', $paInterna['cst_icms']);
        $this->assertSame('18.0000', $paInterna['p_icms']);
        $this->assertSame('01', $paInterna['cst_pis']);
        $this->assertSame('6102', $revOutra['cfop']);
        $this->assertNull($paInterna['csosn']);

        $this->assertSame('Uma NF-e', $res->json('data.emissao_mista.documento'));
        $this->assertSame('VENDA DE PRODUCAO E DE MERCADORIA DE TERCEIROS', $res->json('data.emissao_mista.nat_op'));
        $mistaInterna = collect($res->json('data.emissao_mista.destinos'))->firstWhere('destino', 'mesma_uf');
        $this->assertSame('VENDA DE PRODUCAO E DE MERCADORIA DE TERCEIROS', $mistaInterna['nat_op']);
        $cfopsMista = collect($mistaInterna['itens'])->pluck('cfop')->all();
        $this->assertContains('5101', $cfopsMista);
        $this->assertContains('5102', $cfopsMista);
        $this->assertSame([], $mistaInterna['bloqueios']);

        foreach ($res->json('data.perfis_emissao') as $perfil) {
            $this->assertContains(3, $perfil['aplica_crt']);
            $this->assertNull($perfil['csosn']);
        }
        $this->assertNotEmpty($res->json('data.perfis_outros_enquadramentos'));
        foreach ($res->json('data.perfis_outros_enquadramentos') as $perfil) {
            $this->assertNotContains(3, $perfil['aplica_crt'] ?? []);
        }

        Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'REV-FICHA-SEM-NCM',
            'familia' => 'REV',
            'descricao_fiscal' => 'REVENDA',
            'unidade_comercial' => 'UN',
            'situacao' => 'ATIVO',
        ]);

        $comGap = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/ficha')
            ->assertOk();
        $this->assertFalse($comGap->json('data.situacao.apto'));
        $this->assertSame(['REV-FICHA-SEM-NCM'], $comGap->json('data.ncm.venda.rev.faltando'));
        $this->assertStringContainsString('NCM de 8 dígitos', (string) $comGap->json('data.situacao.frase'));
    }

    public function test_ficha_lista_sku_sem_ncm_somente_da_emp_do_contexto(): void
    {
        Sanctum::actingAs($this->admin);

        Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'REV-SEM-NCM',
            'familia' => 'REV',
            'descricao_fiscal' => 'REVENDA',
            'unidade_comercial' => 'UN',
            'ncm' => null,
            'situacao' => 'ATIVO',
        ]);
        Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PA-COM-NCM',
            'familia' => 'PA',
            'descricao_fiscal' => 'ETIQUETA',
            'unidade_comercial' => 'UN',
            'ncm' => '39191090',
            'situacao' => 'ATIVO',
        ]);

        $outra = Empresa::query()->create([
            'codigo' => 'EMP-FICHA-OUT',
            'razao_social' => 'Outra EMP LTDA',
            'cnpj' => '33014556000196',
            'regime' => 'LUCRO_REAL',
            'crt' => 3,
            'uf' => 'SP',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);
        Produto::query()->create([
            'empresa_id' => $outra->id,
            'codigo' => 'REV-OUTRA-EMP',
            'familia' => 'REV',
            'descricao_fiscal' => 'OUTRA',
            'unidade_comercial' => 'UN',
            'situacao' => 'ATIVO',
        ]);

        $res = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/ficha')
            ->assertOk();

        $this->assertSame(1, $res->json('data.ncm.venda.rev.faltando_total'));
        $this->assertSame(['REV-SEM-NCM'], $res->json('data.ncm.venda.rev.faltando'));
        $this->assertSame(1, $res->json('data.ncm.venda.pa.com_ncm'));
        $this->assertNotContains('REV-OUTRA-EMP', $res->json('data.ncm.venda.rev.faltando'));
        $this->assertFalse($res->json('data.situacao.apto'));
    }

    public function test_ficha_svc_sem_ncm_nao_conta_como_gap_e_fac_fica_no_cadastro(): void
    {
        Sanctum::actingAs($this->admin);

        Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'SVC-FICHA',
            'familia' => 'SVC',
            'descricao_fiscal' => 'SERVICO',
            'unidade_comercial' => 'UN',
            'ncm' => null,
            'situacao' => 'ATIVO',
        ]);
        Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'FAC-FICHA',
            'familia' => 'FAC',
            'descricao_fiscal' => 'FACA',
            'unidade_comercial' => 'UN',
            'ncm' => null,
            'situacao' => 'ATIVO',
        ]);

        $res = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/ficha')
            ->assertOk();

        $this->assertSame(1, $res->json('data.ncm.cadastro.svc.ativos'));
        $this->assertSame(0, $res->json('data.ncm.cadastro.svc.faltando_total'));
        $this->assertFalse($res->json('data.ncm.cadastro.svc.ncm_exigido'));
        $this->assertSame(1, $res->json('data.ncm.cadastro.fac.faltando_total'));
        $this->assertSame(['FAC-FICHA'], $res->json('data.ncm.cadastro.fac.faltando'));
        $this->assertSame(0, $res->json('data.ncm.venda.pa.faltando_total'));
        $this->assertSame(0, $res->json('data.ncm.venda.rev.faltando_total'));
    }

    public function test_ficha_crt3_sem_perfil_marca_fallback_e_nao_apto(): void
    {
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/ficha')
            ->assertOk()
            ->assertJsonPath('data.usa_fallback_defaults', true)
            ->assertJsonPath('data.situacao.apto', false)
            ->assertJsonPath('data.diagnostico.exige_perfil', true);
    }

    public function test_ficha_exige_permissao_de_leitura(): void
    {
        $leitor = User::query()->create([
            'codigo' => 'USR-FICHA-LER',
            'name' => 'Leitor Fat',
            'email' => 'ficha-ler@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $leitor->givePermissionTo('faturamento.ler');
        $leitor->empresas()->attach([$this->empresa->id]);

        Sanctum::actingAs($leitor);
        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/ficha')
            ->assertOk();

        $sem = User::query()->create([
            'codigo' => 'USR-FICHA-SEM',
            'name' => 'Sem Permissao',
            'email' => 'ficha-sem@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $sem->empresas()->attach([$this->empresa->id]);

        Sanctum::actingAs($sem);
        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/ficha')
            ->assertForbidden();
    }

    public function test_painel_perfil_permanece_inalterado(): void
    {
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'operacoes',
                    'perfis',
                    'diagnostico',
                    'aptidao_go_live',
                ],
            ]);
    }
}
