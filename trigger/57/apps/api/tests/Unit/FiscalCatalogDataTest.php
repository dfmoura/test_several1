<?php

namespace Tests\Unit;

use App\Services\Consulta\FiscalCatalogData;
use App\Services\Consulta\FiscalCatalogService;
use Tests\TestCase;

class FiscalCatalogDataTest extends TestCase
{
    public function test_catalogos_oficiais_tem_totais_da_fonte(): void
    {
        $this->assertCount(18, FiscalCatalogData::cstCbs());
        $this->assertCount(182, FiscalCatalogData::cClassTrib());
        $this->assertCount(14, FiscalCatalogData::cstIpi());
        $this->assertCount(132, FiscalCatalogData::cEnqIpi());

        $integral = collect(FiscalCatalogData::cClassTrib())->firstWhere('codigo', '000001');
        $this->assertNotNull($integral);
        $this->assertTrue((bool) $integral['ind_nfe']);
        $this->assertSame('000', $integral['cst']);

        $reduzida = collect(FiscalCatalogData::cstCbs())->firstWhere('codigo', '200');
        $this->assertSame('Alíquota reduzida', $reduzida['descricao'] ?? null);
    }

    public function test_busca_cclass_trib_e_cenq_respeitam_cst(): void
    {
        $svc = app(FiscalCatalogService::class);

        $achado = $svc->searchCClassTrib('000001', 20);
        $this->assertSame('000001', $achado[0]['codigo'] ?? null);

        $familia = $svc->searchCClassTrib(null, 40, '000');
        $this->assertNotEmpty($familia);
        foreach ($familia as $row) {
            $this->assertSame('000', $row['cst']);
        }

        $saidaNt = $svc->searchCstIpi(null, 20, 'SAIDA', 'nao_tributado');
        $codigos = array_column($saidaNt, 'codigo');
        $this->assertContains('53', $codigos);
        $this->assertNotContains('50', $codigos);

        $isencao = $svc->searchCEnqIpi(null, 40, '52');
        $this->assertNotEmpty($isencao);
        foreach ($isencao as $row) {
            $this->assertSame('301-399', $row['faixa']);
        }
    }
}
