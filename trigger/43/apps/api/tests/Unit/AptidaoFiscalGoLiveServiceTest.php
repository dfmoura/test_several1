<?php

namespace Tests\Unit;

use App\Models\Empresa;
use App\Services\Fiscal\AptidaoFiscalGoLiveService;
use App\Services\Fiscal\PerfilFiscalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AptidaoFiscalGoLiveServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_crt3_sem_perfil_nao_esta_apto(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-GO-1',
            'razao_social' => 'Go Live LTDA',
            'cnpj' => '01423183000110',
            'regime' => 'LUCRO_PRESUMIDO',
            'crt' => 3,
            'uf' => 'MG',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
        ]);

        $out = app(AptidaoFiscalGoLiveService::class)->paraEmpresa($empresa);

        $this->assertFalse($out['apto']);
        $ids = array_column($out['itens'], 'id');
        $this->assertContains('perfil_venda_pa', $ids);
        $this->assertNotEmpty($out['pendencias']);
    }

    public function test_crt3_com_perfil_pa_marca_item_ok(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-GO-2',
            'razao_social' => 'Go Live PA LTDA',
            'cnpj' => '00000000000191',
            'regime' => 'LUCRO_PRESUMIDO',
            'crt' => 3,
            'uf' => 'MG',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'ie' => '1234567890123',
            'ie_status' => 'OK',
            'cnae' => '1813099',
            'logradouro' => 'RUA A',
            'numero' => '1',
            'bairro' => 'CENTRO',
            'municipio' => 'UBERLANDIA',
            'cep' => '38400000',
            'ibge' => '3170206',
        ]);

        app(PerfilFiscalService::class)->upsertRegimeNormal($empresa, [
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
        ]);

        $out = app(AptidaoFiscalGoLiveService::class)->paraEmpresa($empresa->fresh());
        $pa = collect($out['itens'])->firstWhere('id', 'perfil_venda_pa');
        $this->assertNotNull($pa);
        $this->assertTrue($pa['ok']);
    }
}
