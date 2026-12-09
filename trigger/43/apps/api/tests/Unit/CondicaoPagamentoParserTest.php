<?php

namespace Tests\Unit;

use App\Services\Financeiro\CondicaoPagamentoParser;
use PHPUnit\Framework\TestCase;

class CondicaoPagamentoParserTest extends TestCase
{
    private CondicaoPagamentoParser $parser;

    protected function setUp(): void
    {
        parent::setUp();
        $this->parser = new CondicaoPagamentoParser;
    }

    public function test_a_vista(): void
    {
        $p = $this->parser->parse('À vista');
        $this->assertCount(1, $p);
        $this->assertSame(0, $p[0]['dias']);
        $this->assertFalse($p[0]['sinal']);
    }

    public function test_n_ddl(): void
    {
        $p = $this->parser->parse('28 DDL');
        $this->assertCount(1, $p);
        $this->assertSame(28, $p[0]['dias']);
    }

    public function test_parcelas_iguais(): void
    {
        $p = $this->parser->parse('14/28/42');
        $this->assertCount(3, $p);
        $this->assertSame([14, 28, 42], array_column($p, 'dias'));
    }

    public function test_parcelas_com_sufixo_dias(): void
    {
        $p = $this->parser->parse('30/60/90 dias');
        $this->assertCount(3, $p);
        $this->assertSame([30, 60, 90], array_column($p, 'dias'));
    }

    public function test_sinal_mais_saldo(): void
    {
        $p = $this->parser->parse('50% sinal + 50% 28 DDL');
        $this->assertCount(2, $p);
        $this->assertTrue($p[0]['sinal']);
        $this->assertSame(0, $p[0]['dias']);
        $this->assertFalse($p[1]['sinal']);
        $this->assertSame(28, $p[1]['dias']);

        $apos = $this->parser->aposAdiantamento($p, true);
        $this->assertCount(1, $apos);
        $this->assertSame(28, $apos[0]['dias']);
        $this->assertSame('1.00000000', $apos[0]['peso']);
    }

    public function test_sinal_mais_saldo_em_dias(): void
    {
        $p = $this->parser->parse('50% sinal + 50% 30 dias');
        $this->assertCount(2, $p);
        $this->assertTrue($p[0]['sinal']);
        $this->assertSame(30, $p[1]['dias']);
        $this->assertSame('50', $this->parser->percentualSinal('50% sinal + 50% 30 dias'));
    }

    public function test_entrada_conta_como_sinal(): void
    {
        $p = $this->parser->parse('40% entrada + 60% 28 DDL');
        $this->assertTrue($p[0]['sinal']);
        $this->assertSame('40', $this->parser->percentualSinal('40% entrada + 60% 28 DDL'));
    }

    public function test_sinal_sem_adiantamento_mantem_duas_parcelas(): void
    {
        $p = $this->parser->parse('50% sinal + 50% 28 DDL');
        $apos = $this->parser->aposAdiantamento($p, false);
        $this->assertCount(2, $apos);
    }

    public function test_ratear_ultima_parcela_absorve_arredondamento(): void
    {
        $p = $this->parser->parse('14/28/42');
        $linhas = $this->parser->ratear('100.00', $p, new \DateTimeImmutable('2026-08-13'));
        $this->assertCount(3, $linhas);
        $soma = '0.00';
        foreach ($linhas as $l) {
            $soma = bcadd($soma, $l['valor'], 2);
        }
        $this->assertSame('100.00', $soma);
        $this->assertSame('2026-08-27', $linhas[0]['vencimento']);
        $this->assertSame('2026-09-10', $linhas[1]['vencimento']);
        $this->assertSame('2026-09-24', $linhas[2]['vencimento']);
    }

    public function test_vazio_vira_28_ddl(): void
    {
        $p = $this->parser->parse(null);
        $this->assertSame(28, $p[0]['dias']);
    }

    public function test_pix_antecipado_e_n_dias(): void
    {
        $pix = $this->parser->parse('PIX antecipado');
        $this->assertCount(1, $pix);
        $this->assertSame(0, $pix[0]['dias']);
        $this->assertStringContainsString('antecipado', $pix[0]['rotulo']);

        $dias = $this->parser->parse('30 dias');
        $this->assertCount(1, $dias);
        $this->assertSame(30, $dias[0]['dias']);
    }

    public function test_avaliar_reconhece_canonicos(): void
    {
        foreach (['28 DDL', 'À vista', 'PIX antecipado', '14/28/42', '50% sinal + 50% 28 DDL', '30 dias', '30/60/90 dias', '50% sinal + 50% 30 dias'] as $texto) {
            $a = $this->parser->avaliar($texto);
            $this->assertTrue($a['reconhecida'], $texto.' → '.implode('; ', $a['problemas']));
            $this->assertSame([], $a['problemas'], $texto);
        }
    }

    public function test_avaliar_rejeita_texto_livre_percentual_incompleto_e_prazo_omitido(): void
    {
        $livre = $this->parser->avaliar('conforme combinado');
        $this->assertFalse($livre['reconhecida']);
        $this->assertNotEmpty($livre['problemas']);
        $this->assertStringContainsString('não reconhecida', $livre['parcelas'][0]['rotulo']);

        $pct = $this->parser->avaliar('30% sinal + 50% 28 DDL');
        $this->assertFalse($pct['reconhecida']);
        $this->assertTrue(
            (bool) array_filter($pct['problemas'], static fn (string $p) => str_contains($p, '100%')),
        );

        $parte = $this->parser->avaliar('50% sinal + 28 DDL');
        $this->assertFalse($parte['reconhecida']);
        $this->assertTrue(
            (bool) array_filter($parte['problemas'], static fn (string $p) => str_contains($p, '%')),
        );

        $omitido = $this->parser->avaliar('50% sinal + 50%');
        $this->assertFalse($omitido['reconhecida']);
        $this->assertTrue(
            (bool) array_filter($omitido['problemas'], static fn (string $p) => str_contains($p, 'prazo')),
        );
    }

    public function test_preview_expoe_parcelas_e_sinal(): void
    {
        $prev = $this->parser->preview('30% sinal + 70% 28 DDL');
        $this->assertTrue($prev['reconhecida']);
        $this->assertSame('30', $prev['percentual_sinal']);
        $this->assertCount(2, $prev['parcelas']);
        $this->assertSame('30', $prev['parcelas'][0]['peso_pct']);
        $this->assertSame('70', $prev['parcelas'][1]['peso_pct']);
    }
}
