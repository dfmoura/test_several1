<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\PerfilFiscal;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * Contrato HTTP do perfil regime normal — regressão do whitelist (IPI/cEnq/base legal).
 */
class PerfilFiscalRegimeNormalTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('empresas.gerir', 'web');

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-PF-RN',
            'razao_social' => 'Regime Normal HTTP LTDA',
            'nome_fantasia' => 'RN',
            'cnpj' => '01423183000110',
            'regime' => 'LUCRO_PRESUMIDO',
            'crt' => 3,
            'uf' => 'MG',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $this->admin = User::query()->create([
            'codigo' => 'USR-PF-RN',
            'name' => 'Admin Perfil',
            'email' => 'perfil-rn@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->admin->givePermissionTo('empresas.gerir');
        $this->admin->empresas()->attach([$this->empresa->id]);
    }

    public function test_post_regime_normal_persiste_ipi_cenq_e_base_legal(): void
    {
        Sanctum::actingAs($this->admin);

        $res = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'VENDA_PA',
                'cst_icms' => '00',
                'p_icms' => '18',
                'cst_pis' => '01',
                'p_pis' => '0.65',
                'cst_cofins' => '01',
                'p_cofins' => '3',
                'cst_ipi' => '53',
                'c_enq' => '999',
                'p_ipi' => '0',
                'base_legal_icms' => '',
                'cfop_interno' => '5101',
                'cfop_interestadual' => '6101',
                'nat_op' => 'VENDA DE PRODUCAO DO ESTABELECIMENTO',
            ]);

        $res->assertOk()
            ->assertJsonPath('data.diagnostico.apto_emissao_regime', true)
            ->assertJsonPath('data.perfil.cst_ipi', '53')
            ->assertJsonPath('data.perfil.c_enq', '999');

        $perfilId = (int) $res->json('data.perfil.id');
        $this->assertGreaterThan(0, $perfilId);

        $perfil = PerfilFiscal::query()->find($perfilId);
        $this->assertNotNull($perfil);
        $this->assertTrue($perfil->aplicaCrt(3));
        $this->assertSame('53', $perfil->cst_ipi);
        $this->assertSame('999', $perfil->c_enq);
        $this->assertSame('00', $perfil->cst_icms);
    }

    public function test_remessa_regime_normal_nao_herda_pis_da_venda(): void
    {
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'REMESSA_CONSERTO',
                'cst_icms' => '41',
                'p_icms' => '0',
                'cst_ipi' => '53',
                'c_enq' => '999',
                'p_ipi' => '0',
                'base_legal_icms' => 'Art. 7 RICMS/MG',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['cst_pis']);

        $ok = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'REMESSA_CONSERTO',
                'cst_icms' => '41',
                'p_icms' => '0',
                'cst_pis' => '08',
                'p_pis' => '0',
                'cst_cofins' => '08',
                'p_cofins' => '0',
                'cst_ipi' => '53',
                'c_enq' => '999',
                'p_ipi' => '0',
                'base_legal_icms' => 'Art. 7 RICMS/MG',
            ])
            ->assertOk();
        $this->assertSame('08', $ok->json('data.perfil.cst_pis'));
        $this->assertSame('REMESSA_CONSERTO', $ok->json('data.perfil.operacao_finalidade'));
    }

    public function test_simples_grava_csosn_proprio_da_remessa(): void
    {
        $this->empresa->update(['crt' => 1, 'regime' => 'SIMPLES_NACIONAL']);
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'VENDA_PA',
                'cst_icms' => '00',
                'p_icms' => '18',
                'cst_ipi' => '53',
                'c_enq' => '999',
            ])
            ->assertStatus(422);

        $res = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/remessa-simples', [
                'csosn' => '400',
            ])
            ->assertOk();
        $this->assertSame('400', $res->json('data.perfil.csosn'));
        $this->assertSame('REMESSA_CONSERTO', $res->json('data.perfil.operacao_finalidade'));

        $venda = PerfilFiscal::query()
            ->where('empresa_id', $this->empresa->id)
            ->whereHas('operacao', fn ($q) => $q->where('finalidade', 'VENDA_PA'))
            ->where('ativo', true)
            ->first();
        $this->assertNotNull($venda);
        $this->assertSame('102', $venda->csosn);
    }

    public function test_post_regime_normal_sem_cenq_rejeita_com_mensagem_clara(): void
    {
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'VENDA_PA',
                'cst_icms' => '00',
                'p_icms' => '18',
                'cst_pis' => '01',
                'p_pis' => '0.65',
                'cst_cofins' => '01',
                'p_cofins' => '3',
                'cst_ipi' => '53',
                'c_enq' => '',
                'p_ipi' => '0',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['c_enq']);
    }

    public function test_painel_diagnostico_separa_pa_e_rev(): void
    {
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/perfis-fiscais/regime-normal', [
                'finalidade' => 'VENDA_PA',
                'cst_icms' => '00',
                'p_icms' => '18',
                'cst_pis' => '01',
                'p_pis' => '0.65',
                'cst_cofins' => '01',
                'p_cofins' => '3',
                'cst_ipi' => '53',
                'c_enq' => '999',
                'p_ipi' => '0',
            ])
            ->assertOk();

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais')
            ->assertOk()
            ->assertJsonPath('data.diagnostico.completo_venda_pa', true)
            ->assertJsonPath('data.diagnostico.completo_venda_rev', false)
            ->assertJsonPath('data.diagnostico.apto_emissao_regime', true)
            ->assertJsonStructure([
                'data' => [
                    'aptidao_go_live' => [
                        'apto',
                        'itens',
                        'pendencias',
                        'avisos',
                    ],
                ],
            ]);
    }

    public function test_aptidao_go_live_endpoint(): void
    {
        Sanctum::actingAs($this->admin);

        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->getJson('/api/v1/perfis-fiscais/aptidao-go-live')
            ->assertOk()
            ->assertJsonPath('data.apto', false)
            ->assertJsonStructure([
                'data' => [
                    'itens' => [
                        ['id', 'ok', 'obrigatorio', 'titulo', 'detalhe'],
                    ],
                ],
            ]);
    }
}
