<?php

namespace Tests\Unit;

use App\Services\Producao\OrdemProducaoService;
use App\Support\PadraoDecimal;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/**
 * Largura do papel da OP = largura_cm × colunas × 10 (bcmath · SCALE_DIM).
 * Sem float na cadeia; sem arredondar 249→250 por conveniência.
 */
class OrdemProducaoLarguraMmTest extends TestCase
{
    #[DataProvider('specs')]
    public function test_largura_mm_canonica(array $spec, ?string $esperado): void
    {
        $mm = OrdemProducaoService::larguraMmEspecificacao($spec);
        $this->assertSame($esperado, $mm);
        if ($esperado !== null) {
            $this->assertTrue(PadraoDecimal::hasValidScale($esperado, PadraoDecimal::SCALE_DIM));
        }
    }

    /**
     * @return array<string, array{0: array<string, mixed>, 1: ?string}>
     */
    public static function specs(): array
    {
        return [
            '8,3 cm × 3 = 249 mm (spec comercial)' => [
                ['largura_cm' => '8.3', 'colunas' => 3],
                '249.00',
            ],
            'vírgula BR' => [
                ['largura_cm' => '8,3', 'colunas' => 3],
                '249.00',
            ],
            '12,45 × 2 = 249' => [
                ['largura_cm' => '12.45', 'colunas' => 2],
                '249.00',
            ],
            '25 × 1 = 250' => [
                ['largura_cm' => '25', 'colunas' => 1],
                '250.00',
            ],
            '5 × 5 = 250' => [
                ['largura_cm' => '5', 'colunas' => 5],
                '250.00',
            ],
            '10 × 2 = 200 (ensaio coleta)' => [
                ['largura_cm' => '10', 'colunas' => 2],
                '200.00',
            ],
            'dízima 8,3333 × 3 → 250,00 (half-up SCALE_DIM)' => [
                ['largura_cm' => '8.3333', 'colunas' => 3],
                '250.00',
            ],
            'sem colunas → 1' => [
                ['largura_cm' => '21'],
                '210.00',
            ],
            'larguraCm alias' => [
                ['larguraCm' => '10.0', 'colunas' => 2],
                '200.00',
            ],
            'ausente' => [
                ['colunas' => 2],
                null,
            ],
            'zero' => [
                ['largura_cm' => '0', 'colunas' => 2],
                null,
            ],
        ];
    }

    public function test_json_numero_nao_usa_float_na_multiplicacao(): void
    {
        // json_decode devolve float; o motor normaliza sem (float)*10*colunas.
        $spec = json_decode('{"largura_cm":8.3,"colunas":3}', true);
        $this->assertSame('249.00', OrdemProducaoService::larguraMmEspecificacao($spec));
    }
}
