<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Models\Produto;
use App\Models\ProdutoGrupo;
use App\Services\Comercial\FamiliaFiscalPaResolver;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class FamiliaFiscalPaResolverTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private FamiliaFiscalPaResolver $resolver;

    private Produto $paFilme;

    private Produto $paPapel;

    private Produto $mpFilme;

    private Produto $mpPapel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-PAF1',
            'razao_social' => 'PA Fiscal',
            'cnpj' => '11222333000181',
            'situacao' => 'ATIVA',
        ]);

        $gFilme = ProdutoGrupo::query()->create([
            'codigo' => 'MP-FLM',
            'nome' => 'Filmes',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
        $gPapel = ProdutoGrupo::query()->create([
            'codigo' => 'MP-PAP',
            'nome' => 'Papéis',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);

        $this->mpFilme = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-FLM-001',
            'familia' => 'MP',
            'grupo' => 'MP-FLM',
            'grupo_id' => $gFilme->id,
            'descricao_fiscal' => 'BOPP FOSCO',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);
        $this->mpPapel = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-PAP-001',
            'familia' => 'MP',
            'grupo' => 'MP-PAP',
            'grupo_id' => $gPapel->id,
            'descricao_fiscal' => 'COUCHE BRILHO',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);

        $this->paFilme = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PA-ETQ-001',
            'familia' => 'PA',
            'grupo' => 'PA-ETQ',
            'descricao_fiscal' => 'ETIQUETAS BOPP',
            'ncm' => '39191090',
            'unidade_comercial' => 'MIL',
            'unidade_interna' => 'MIL',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);
        $this->paPapel = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PA-ETQ-002',
            'familia' => 'PA',
            'grupo' => 'PA-ETQ',
            'descricao_fiscal' => 'ETIQUETAS PAPEL',
            'ncm' => '48114190',
            'unidade_comercial' => 'MIL',
            'unidade_interna' => 'MIL',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);

        $this->resolver = app(FamiliaFiscalPaResolver::class);
    }

    public function test_mp_flm_resolve_pa_etq_001(): void
    {
        $pa = $this->resolver->resolver($this->empresa, [
            'papel_produto_id' => $this->mpFilme->id,
        ]);

        $this->assertNotNull($pa);
        $this->assertSame($this->paFilme->id, $pa->id);
        $this->assertSame('PA-ETQ-001', $pa->codigo);
    }

    public function test_mp_pap_resolve_pa_etq_002(): void
    {
        $pa = $this->resolver->resolver($this->empresa, [
            'papel_produto_id' => $this->mpPapel->id,
        ]);

        $this->assertNotNull($pa);
        $this->assertSame($this->paPapel->id, $pa->id);
        $this->assertSame('PA-ETQ-002', $pa->codigo);
    }

    public function test_sem_papel_produto_id_cai_no_primeiro_pa_etq(): void
    {
        $pa = $this->resolver->resolver($this->empresa, []);

        $this->assertNotNull($pa);
        $this->assertSame('PA-ETQ-001', $pa->codigo);
    }

    public function test_alvo_ausente_cai_no_fallback_primeiro_pa(): void
    {
        $this->paPapel->update(['situacao' => 'INATIVO']);

        $pa = $this->resolver->resolver($this->empresa, [
            'papel_produto_id' => $this->mpPapel->id,
        ]);

        $this->assertNotNull($pa);
        $this->assertSame('PA-ETQ-001', $pa->codigo);
    }

    public function test_codigo_alvo_por_substrato(): void
    {
        $this->assertSame(
            'PA-ETQ-001',
            $this->resolver->codigoAlvoPorSubstrato($this->empresa, [
                'papel_produto_id' => $this->mpFilme->id,
            ])
        );
        $this->assertSame(
            'PA-ETQ-002',
            $this->resolver->codigoAlvoPorSubstrato($this->empresa, [
                'papel_produto_id' => $this->mpPapel->id,
            ])
        );
        $this->assertNull(
            $this->resolver->codigoAlvoPorSubstrato($this->empresa, [])
        );
    }
}
