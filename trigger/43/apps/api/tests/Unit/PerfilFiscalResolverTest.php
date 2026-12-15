<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Services\Fiscal\FiscalSaidaDefaults;
use App\Services\Fiscal\PerfilFiscalResolver;
use App\Services\Fiscal\PerfilFiscalSeedService;
use App\Services\Fiscal\PerfilFiscalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class PerfilFiscalResolverTest extends TestCase
{
    use RefreshDatabase;

    public function test_simples_nao_exige_perfil_e_fallback_defaults(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-PF1',
            'razao_social' => 'Simples LTDA',
            'cnpj' => '01423183000110',
            'regime' => 'SIMPLES_NACIONAL',
            'crt' => 1,
            'uf' => 'MG',
            'situacao' => 'ATIVA',
        ]);

        $resolver = app(PerfilFiscalResolver::class);
        $this->assertFalse($resolver->exigePerfilConfigurado($empresa));
        $this->assertTrue($resolver->perfilEmitenteCompleto($empresa));

        $trib = $resolver->paraItem($empresa, 'PA-ETQ', null, 'MG', 'MG');
        $this->assertSame('defaults', $trib['fonte']);
        $this->assertSame(FiscalSaidaDefaults::CFOP_PA_INTERNO, $trib['cfop']);
        $this->assertSame(FiscalSaidaDefaults::CSOSN_SIMPLES, $trib['csosn']);
    }

    public function test_crt3_sem_perfil_incompleto_com_perfil_completo(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-PF2',
            'razao_social' => 'Lucro Real LTDA',
            'cnpj' => '00000000000191',
            'regime' => 'LUCRO_REAL',
            'crt' => 3,
            'uf' => 'MG',
            'situacao' => 'ATIVA',
        ]);

        $resolver = app(PerfilFiscalResolver::class);
        $this->assertTrue($resolver->exigePerfilConfigurado($empresa));
        $this->assertFalse($resolver->perfilEmitenteCompleto($empresa));

        app(PerfilFiscalSeedService::class)->ensureCanonicos($empresa);
        $this->assertFalse($resolver->perfilEmitenteCompleto($empresa));

        app(PerfilFiscalService::class)->upsertRegimeNormal($empresa, [
            'finalidade' => 'VENDA_PA',
            'cst_icms' => '00',
            'p_icms' => '18',
        ]);

        $this->assertTrue($resolver->perfilEmitenteCompleto($empresa->fresh()));

        $trib = $resolver->paraItem($empresa->fresh(), 'PA-ETQ', null, 'MG', 'SP');
        $this->assertSame('perfil', $trib['fonte']);
        $this->assertSame('00', $trib['cst_icms']);
        $this->assertSame(FiscalSaidaDefaults::CFOP_PA_INTERESTADUAL, $trib['cfop']);
        $this->assertSame('18.0000', $trib['p_icms']);
    }
}
