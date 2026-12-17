<?php

namespace Tests\Unit;

use App\Support\PartidaBobina;
use PHPUnit\Framework\TestCase;

class PartidaBobinaTest extends TestCase
{
    public function test_exemplo_18cm_para_15_5cm_conserva_area(): void
    {
        // 18 cm × 1000 m → necessidade 15,5 cm × 300 m
        $plano = PartidaBobina::planejar('180', '1000', '155', '300', 42);

        $this->assertTrue($plano['aplica']);
        $this->assertSame(42, $plano['lote_pai_id']);
        $this->assertSame('180.00', $plano['L_p']);
        $this->assertSame('155.00', $plano['L_n']);
        $this->assertSame('300.00', $plano['C_u']);
        $this->assertSame('180.0000', $plano['area_pai']);
        $this->assertSame('46.5000', $plano['area_consumida']);
        $this->assertSame('25.00', $plano['refile']['largura_mm']);
        $this->assertSame('1000.00', $plano['refile']['comprimento_m']);
        $this->assertSame('25.0000', $plano['refile']['qtde']);
        $this->assertSame('155.00', $plano['sobra']['largura_mm']);
        $this->assertSame('700.00', $plano['sobra']['comprimento_m']);
        $this->assertSame('108.5000', $plano['sobra']['qtde']);
    }

    public function test_medida_exata_nao_aplica_partida(): void
    {
        $plano = PartidaBobina::planejar('155', '1000', '155', '300');

        $this->assertFalse($plano['aplica']);
    }

    public function test_mais_estreita_recusa(): void
    {
        $plano = PartidaBobina::planejar('140', '1000', '155', '300');

        $this->assertFalse($plano['aplica']);
        $this->assertStringContainsString('estreita', (string) $plano['mensagem']);
    }

    public function test_comprimento_insuficiente_recusa(): void
    {
        $plano = PartidaBobina::planejar('180', '200', '155', '300');

        $this->assertFalse($plano['aplica']);
        $this->assertStringContainsString('Comprimento', (string) $plano['mensagem']);
    }

    public function test_partida_multi_volume_aloca_cu_por_bobina(): void
    {
        // Necessidade 1.707,04 m @ 155 mm · 2× (180×1000) → 2 refiles + 1 sobra.
        $vol1 = PartidaBobina::planejar('180', '1000', '155', '1707.04', 1, '1000');
        $vol2 = PartidaBobina::planejar('180', '1000', '155', '1707.04', 2, '707.04');

        $this->assertTrue($vol1['aplica'], (string) ($vol1['mensagem'] ?? ''));
        $this->assertTrue($vol2['aplica'], (string) ($vol2['mensagem'] ?? ''));
        $this->assertSame('1000.00', $vol1['C_u']);
        $this->assertNull($vol1['sobra']);
        $this->assertSame('25.00', $vol1['refile']['largura_mm']);
        $this->assertSame('1000.00', $vol1['refile']['comprimento_m']);
        $this->assertSame('155.0000', $vol1['area_consumida']);

        $this->assertSame('707.04', $vol2['C_u']);
        $this->assertSame('25.00', $vol2['refile']['largura_mm']);
        $this->assertSame('1000.00', $vol2['refile']['comprimento_m']);
        $this->assertSame('155.00', $vol2['sobra']['largura_mm']);
        $this->assertSame('292.96', $vol2['sobra']['comprimento_m']);

        $bobinas = array_merge(
            PartidaBobina::bobinasRetorno(PartidaBobina::paraPersistencia($vol1)),
            PartidaBobina::bobinasRetorno(PartidaBobina::paraPersistencia($vol2)),
        );
        $this->assertCount(3, $bobinas);
        $tipos = array_count_values(array_column($bobinas, 'tipo'));
        $this->assertSame(2, $tipos['refile']);
        $this->assertSame(1, $tipos['sobra']);
    }

    public function test_sem_sobra_de_comprimento_quando_usa_tudo(): void
    {
        $plano = PartidaBobina::planejar('180', '300', '155', '300');

        $this->assertTrue($plano['aplica']);
        $this->assertNotNull($plano['refile']);
        $this->assertNull($plano['sobra']);
        $this->assertSame('54.0000', $plano['area_pai']);
        $this->assertSame('46.5000', $plano['area_consumida']);
        $this->assertSame('7.5000', $plano['refile']['qtde']);
    }

    public function test_cabivel_aceita_mais_larga_e_exata(): void
    {
        $this->assertTrue(PartidaBobina::cabeNaLargura('180', '155', PartidaBobina::MODO_CABIVEL));
        $this->assertTrue(PartidaBobina::cabeNaLargura('155', '155', PartidaBobina::MODO_CABIVEL));
        $this->assertTrue(PartidaBobina::cabeNaLargura('155.4', '155', PartidaBobina::MODO_CABIVEL));
        $this->assertFalse(PartidaBobina::cabeNaLargura('154', '155', PartidaBobina::MODO_CABIVEL));
    }

    public function test_exato_rejeita_mais_larga(): void
    {
        $this->assertFalse(PartidaBobina::cabeNaLargura('180', '155', PartidaBobina::MODO_EXATO));
        $this->assertTrue(PartidaBobina::cabeNaLargura('155', '155', PartidaBobina::MODO_EXATO));
    }

    public function test_grupos_partida(): void
    {
        $this->assertTrue(PartidaBobina::produtoPermitePartida('MP-PAP-EXACT', null));
        $this->assertTrue(PartidaBobina::produtoPermitePartida(null, 'MP-FLM'));
        $this->assertFalse(PartidaBobina::produtoPermitePartida('MP-TEC-40', 'MP-TEC'));
        $this->assertFalse(PartidaBobina::produtoPermitePartida('MP-ADF', null));
    }

    public function test_passa_comprimento_mesma_medida(): void
    {
        // 15,5 cm × 1000 m · usa 300 m → Passa 700 m
        $plano = PartidaBobina::planejarSobraComprimento('155', '1000', '155', '300', 7);

        $this->assertTrue($plano['aplica']);
        $this->assertSame(PartidaBobina::TIPO_SOBRA_COMPRIMENTO, $plano['tipo']);
        $this->assertNull($plano['refile']);
        $this->assertSame('155.00', $plano['sobra']['largura_mm']);
        $this->assertSame('700.00', $plano['sobra']['comprimento_m']);
        $this->assertSame('108.5000', $plano['sobra']['qtde']);
        $this->assertSame('108.5000', PartidaBobina::areaRetorno(PartidaBobina::paraPersistencia($plano)));

        $bobinas = PartidaBobina::bobinasRetorno(PartidaBobina::paraPersistencia($plano));
        $this->assertCount(1, $bobinas);
        $this->assertSame('sobra', $bobinas[0]['tipo']);
        $this->assertSame('7-sobra', $bobinas[0]['chave']);
        $this->assertSame('700.00', $bobinas[0]['comprimento_m']);
    }

    public function test_passa_comprimento_metros_fracionarios_conserva_area(): void
    {
        // Caso vivo: 155×1000 · C_u=264,59 → sobra ~735,41 (sem falhar 155,0001≠155).
        $plano = PartidaBobina::planejarSobraComprimento('155', '1000', '155', '264.59', 11, '264.59');

        $this->assertTrue($plano['aplica'], (string) ($plano['mensagem'] ?? ''));
        $this->assertSame('155.0000', $plano['area_pai']);
        $soma = bcadd($plano['area_consumida'], $plano['sobra']['qtde'], 4);
        $this->assertSame('155.0000', $soma);
        $this->assertSame('155.00', $plano['sobra']['largura_mm']);
        $this->assertSame('735.41', $plano['sobra']['comprimento_m']);
    }

    public function test_passa_comprimento_volume_inteiro_cu_zero(): void
    {
        // 2º volume além da necessidade: C_u=0 → bobina inteira volta.
        $plano = PartidaBobina::planejarSobraComprimento('155', '1000', '155', '264.59', 22, '0');

        $this->assertTrue($plano['aplica'], (string) ($plano['mensagem'] ?? ''));
        $this->assertSame('0.00', $plano['C_u']);
        $this->assertSame('0.0000', $plano['area_consumida']);
        $this->assertSame('155.00', $plano['sobra']['largura_mm']);
        $this->assertSame('1000.00', $plano['sobra']['comprimento_m']);
        $this->assertSame('155.0000', $plano['sobra']['qtde']);
    }

    public function test_partida_cu_zero_refile_mais_sobra_inteira(): void
    {
        $plano = PartidaBobina::planejar('180', '1000', '155', '300', 9, '0');

        $this->assertTrue($plano['aplica'], (string) ($plano['mensagem'] ?? ''));
        $this->assertSame('0.0000', $plano['area_consumida']);
        $this->assertSame('25.0000', $plano['refile']['qtde']);
        $this->assertSame('1000.00', $plano['refile']['comprimento_m']);
        $this->assertSame('155.0000', $plano['sobra']['qtde']);
        $this->assertSame('1000.00', $plano['sobra']['comprimento_m']);
    }

    public function test_avaria_prioriza_sobra_antes_de_producao(): void
    {
        $persist = PartidaBobina::paraPersistencia(
            PartidaBobina::planejarSobraComprimento('155', '1000', '155', '300', 7)
        );
        // Passa 108,5 · avaria 10 → só sobra; produção intacta.
        $r = PartidaBobina::aplicarAvariaPrioridadeRetorno($persist, '10.0000');
        $this->assertFalse($r['feriu_producao']);
        $this->assertSame('10.0000', $r['baldes']['sobra']);
        $this->assertSame('0.0000', $r['baldes']['producao']);
        $this->assertSame('46.5000', $r['plano']['area_consumida']);
        $this->assertSame('98.5000', $r['plano']['sobra']['qtde']);
        $this->assertNotNull($r['plano']['sobra']);
    }

    public function test_avaria_excede_retorno_feriu_producao(): void
    {
        $persist = PartidaBobina::paraPersistencia(
            PartidaBobina::planejarSobraComprimento('155', '1000', '155', '300', 7)
        );
        // Passa 108,5 + produção 46,5 = 155; avaria 120 → 108,5 sobra + 11,5 produção.
        $r = PartidaBobina::aplicarAvariaPrioridadeRetorno($persist, '120.0000');
        $this->assertTrue($r['feriu_producao']);
        $this->assertSame('108.5000', $r['baldes']['sobra']);
        $this->assertSame('11.5000', $r['baldes']['producao']);
        $this->assertNull($r['plano']['sobra']);
        $this->assertSame('35.0000', $r['plano']['area_consumida']);
        $this->assertSame('0.0000', $r['plano']['area_retorno']);
        $this->assertArrayNotHasKey('bobinas', $r['plano']);
    }
}
