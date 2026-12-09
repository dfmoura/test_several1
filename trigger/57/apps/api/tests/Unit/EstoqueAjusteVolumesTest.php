<?php

namespace Tests\Unit;

use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Modelo;
use App\Models\Produto;
use App\Models\User;
use App\Services\Estoque\EstoqueMovimentoService;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Produtos\ModeloService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * Entrada manual (AJUSTE) com composição opcional — paridade ADR_015 / Receber NF.
 */
class EstoqueAjusteVolumesTest extends TestCase
{
    use RefreshDatabase;

    private function produto(): Produto
    {
        return Produto::query()->create([
            'codigo' => 'PRD-AJ-VOL',
            'descricao' => 'BOPP lab',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);
    }

    /**
     * Espelha a orquestração de EstoqueController::ajuste (entrada + volumes).
     *
     * @param  list<array{rolos: int, etiquetas_por_rolo: int|string}>  $composicao
     * @return array{movimento_qtde: string, custo: string, volumes_qtde: int, saldo: string}
     */
    private function ajustarEntradaComRolos(
        Produto $produto,
        User $user,
        string $qtde,
        string $modo,
        array $composicao,
        ?string $custoUnitario = '0',
    ): array {
        $volumes = $this->app->make(EstoqueVolumeService::class);
        $movs = $this->app->make(EstoqueMovimentoService::class);

        return DB::transaction(function () use (
            $volumes, $movs, $produto, $user, $qtde, $modo, $composicao, $custoUnitario
        ) {
            $resolved = $volumes->resolverParaEntrada(
                $produto,
                $modo,
                $qtde,
                $composicao,
                null,
                1,
            );
            $custo = $custoUnitario;
            if (
                $resolved['modo'] === 'ROLOS'
                && $custo !== null
                && $custo !== ''
                && bccomp($resolved['qtde_mov'], '0', 6) === 1
            ) {
                $total = bcmul($custo, $qtde, 6);
                $custo = bcdiv($total, $resolved['qtde_mov'], 6);
            }

            $res = $movs->ajusteManual(
                $produto,
                'entrada',
                $resolved['qtde_mov'],
                $user,
                $custo,
                'SALDO_INICIAL',
                $resolved['modo'].' · '.$resolved['n_rolos'].' rolo(s)',
            );
            $criados = $volumes->criarNaEntrada(
                $produto,
                $res['movimento'],
                $resolved['qtdes_internas'],
                null,
                null,
                $user,
            );

            return [
                'movimento_qtde' => (string) $res['movimento']->qtde,
                'custo' => (string) $res['movimento']->custo_unitario,
                'volumes_qtde' => count($criados),
                'saldo' => (string) $res['saldo']->qtde,
                'tipo' => (string) $res['movimento']->tipo,
            ];
        });
    }

    public function test_ajuste_flat_sem_composicao_nao_cria_volumes(): void
    {
        $user = User::factory()->create();
        $produto = $this->produto();
        $movs = $this->app->make(EstoqueMovimentoService::class);

        $res = $movs->ajusteManual($produto, 'entrada', '1000', $user, '0.10', 'SALDO_INICIAL', null);

        $this->assertSame('AJUSTE', $res['movimento']->tipo);
        $this->assertSame('1000.000000', (string) $res['movimento']->qtde);
        $this->assertSame(0, EstoqueVolume::query()->count());
        $this->assertSame('1000.000000', (string) EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde'));
    }

    public function test_ajuste_entrada_etiquetas_com_rolos_mistos(): void
    {
        $user = User::factory()->create();
        $produto = $this->produto();

        $out = $this->ajustarEntradaComRolos(
            $produto,
            $user,
            '5500',
            'ETIQUETAS',
            [
                ['rolos' => 5, 'etiquetas_por_rolo' => 1000],
                ['rolos' => 1, 'etiquetas_por_rolo' => 500],
            ],
            '0.10',
        );

        $this->assertSame('AJUSTE', $out['tipo']);
        $this->assertSame('5500.000000', $out['movimento_qtde']);
        $this->assertSame(6, $out['volumes_qtde']);
        $this->assertSame('5500.000000', $out['saldo']);
        $this->assertSame(6, EstoqueVolume::query()->where('status', 'DISPONIVEL')->count());
        $this->assertSame(1, EstoqueVolume::query()->where('qtde', '500.000000')->count());
    }

    public function test_ajuste_entrada_modo_rolos_converte_custo_por_rolo(): void
    {
        $user = User::factory()->create();
        $produto = $this->produto();

        // 53 rolos × R$ 92,336226 → MOV 53000 · custo ≈ 0,092336 (eco NF 6881)
        $out = $this->ajustarEntradaComRolos(
            $produto,
            $user,
            '53',
            'ROLOS',
            [['rolos' => 53, 'etiquetas_por_rolo' => 1000]],
            '92.336226',
        );

        $this->assertSame('53000.000000', $out['movimento_qtde']);
        $this->assertSame(53, $out['volumes_qtde']);
        $this->assertSame('0.092336', substr($out['custo'], 0, 8));
        $this->assertSame('53000.000000', $out['saldo']);
    }

    public function test_composicao_invalida_nao_gera_mov_nem_volume(): void
    {
        $user = User::factory()->create();
        $produto = $this->produto();
        $volumes = $this->app->make(EstoqueVolumeService::class);

        try {
            $volumes->resolverParaEntrada(
                $produto,
                'ETIQUETAS',
                '10000',
                [['rolos' => 5, 'etiquetas_por_rolo' => 1000]],
                null,
                1,
            );
            $this->fail('Esperava ValidationException');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('itens.1.composicao', $e->errors());
        }

        $this->assertSame(0, EstoqueVolume::query()->count());
        $this->assertNull(EstoqueSaldo::query()->where('produto_id', $produto->id)->first());
    }

    /** ADR_016 — rolos do ajuste carregam o modelo escolhido (paridade Receber NF). */
    public function test_ajuste_entrada_com_modelo_grava_nos_volumes(): void
    {
        $user = User::factory()->create();
        $produto = $this->produto();
        $modelos = $this->app->make(ModeloService::class);
        $volumes = $this->app->make(EstoqueVolumeService::class);
        $movs = $this->app->make(EstoqueMovimentoService::class);

        $resolved = $modelos->resolver(null, 'HYPE DRINK AMORA');
        $this->assertNotNull($resolved);
        $modelo = $resolved['modelo'];
        $modeloSkuNesteDoc = [];
        $modelos->aplicarAoProdutoNaEntrada($produto, $resolved, $modeloSkuNesteDoc);

        $out = DB::transaction(function () use ($volumes, $movs, $produto, $user, $modelo) {
            $resolvedVol = $volumes->resolverParaEntrada(
                $produto,
                'ETIQUETAS',
                '2000',
                [['rolos' => 2, 'etiquetas_por_rolo' => 1000]],
                null,
                1,
            );
            $res = $movs->ajusteManual(
                $produto,
                'entrada',
                $resolvedVol['qtde_mov'],
                $user,
                '0.10',
                'ENTRADA_MANUAL',
                'ETIQUETAS · 2 rolo(s)',
            );
            $criados = $volumes->criarNaEntrada(
                $produto,
                $res['movimento'],
                $resolvedVol['qtdes_internas'],
                null,
                null,
                $user,
                (int) $modelo->id,
            );

            return $criados;
        });

        $this->assertCount(2, $out);
        foreach ($out as $vol) {
            $this->assertSame((int) $modelo->id, (int) $vol->modelo_id);
        }
        $this->assertSame(
            (int) $modelo->id,
            (int) Produto::query()->findOrFail($produto->id)->modelo_id,
        );
        $this->assertInstanceOf(Modelo::class, $modelo);
    }

    /** Sem payload de modelo: volume herda default do SKU (compat). */
    public function test_ajuste_sem_modelo_explicito_usa_default_do_sku(): void
    {
        $user = User::factory()->create();
        $produto = $this->produto();
        $modelos = $this->app->make(ModeloService::class);
        $volumes = $this->app->make(EstoqueVolumeService::class);
        $movs = $this->app->make(EstoqueMovimentoService::class);

        $resolved = $modelos->resolver(null, 'DEFAULT SKU');
        $this->assertNotNull($resolved);
        $produto = $modelos->aplicarAoProduto($produto, $resolved);
        $defaultId = (int) $produto->modelo_id;

        $criados = DB::transaction(function () use ($volumes, $movs, $produto, $user, $defaultId) {
            $resolvedVol = $volumes->resolverParaEntrada(
                $produto,
                'ETIQUETAS',
                '1000',
                [['rolos' => 1, 'etiquetas_por_rolo' => 1000]],
                null,
                1,
            );
            $res = $movs->ajusteManual(
                $produto,
                'entrada',
                $resolvedVol['qtde_mov'],
                $user,
                '0.10',
                'SALDO_INICIAL',
                null,
            );

            return $volumes->criarNaEntrada(
                $produto,
                $res['movimento'],
                $resolvedVol['qtdes_internas'],
                null,
                null,
                $user,
                $defaultId,
            );
        });

        $this->assertCount(1, $criados);
        $this->assertSame($defaultId, (int) $criados[0]->modelo_id);
    }
}
