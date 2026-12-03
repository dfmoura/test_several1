<?php

namespace Tests\Unit;

use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\EstoqueVolume;
use App\Models\Produto;
use App\Models\User;
use App\Services\Entrada\EntradaConfirmacaoService;
use App\Services\Estoque\EstoqueVolumeService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR_015 — rolos com qtde variável; saldo continua em UN.
 */
class EstoqueVolumeServiceTest extends TestCase
{
    use RefreshDatabase;

    public function test_expandir_composicao_mistura_1000_e_500(): void
    {
        $svc = $this->app->make(EstoqueVolumeService::class);
        $q = $svc->expandir([
            ['rolos' => 5, 'etiquetas_por_rolo' => 1000],
            ['rolos' => 1, 'etiquetas_por_rolo' => 500],
        ], null);

        $this->assertCount(6, $q);
        $this->assertSame('1000.000000', $q[0]);
        $this->assertSame('500.000000', $q[5]);
    }

    public function test_validar_soma_rejeita_divergencia(): void
    {
        $produto = Produto::query()->create([
            'codigo' => 'PRD-VOL-1',
            'descricao' => 'BOPP',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        $svc = $this->app->make(EstoqueVolumeService::class);
        $q = $svc->expandir([['rolos' => 10, 'etiquetas_por_rolo' => 1000]], null);

        $this->expectException(ValidationException::class);
        $svc->validarSoma($produto, $q, '5500.000000', 2);
    }

    public function test_confirmar_entrada_cenarios_nfe_6863_com_rolos(): void
    {
        $user = User::factory()->create();
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Ferreira Carvalho',
            'nome_fantasia' => 'FC',
            'crt' => 1,
            'uf' => 'MG',
            'municipio_ibge' => '3170206',
            'serie_nfe_default' => 1,
            'ativa' => true,
        ]);

        $doc = DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-6863',
            'tipo' => 'NFE',
            'chave' => '31261101423183000110550010000068631000000016',
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'destinatario_cnpj' => '67944764000106',
            'preview' => [
                'emitente' => [
                    'nome' => 'RLP ETIQUETAS',
                    'documento' => '01423183000110',
                    'uf' => 'MG',
                ],
                'itens' => [
                    [
                        'n_item' => 1,
                        'c_prod' => '301A3G333N',
                        'x_prod' => 'BOPP BRILHO COLACRIL AC TC',
                        'ncm' => '39191090',
                        'cfop' => '5102',
                        'u_com' => 'UN',
                        'q_com' => '10000.0000',
                        'v_un_com' => '0.09396',
                        'v_prod' => '939.60',
                        'estoqueavel_sugerido' => true,
                    ],
                    [
                        'n_item' => 2,
                        'c_prod' => '301A3G333N',
                        'x_prod' => 'BOPP BRILHO COLACRIL AC TC',
                        'ncm' => '39191090',
                        'cfop' => '5102',
                        'u_com' => 'UN',
                        'q_com' => '5500.0000',
                        'v_un_com' => '0.09396',
                        'v_prod' => '516.78',
                        'estoqueavel_sugerido' => true,
                    ],
                    [
                        'n_item' => 3,
                        'c_prod' => '301A3G333N',
                        'x_prod' => 'BOPP BRILHO COLACRIL AC TC',
                        'ncm' => '39191090',
                        'cfop' => '5102',
                        'u_com' => 'UN',
                        'q_com' => '5550.0000',
                        'v_un_com' => '0.09396',
                        'v_prod' => '521.48',
                        'estoqueavel_sugerido' => true,
                    ],
                ],
            ],
            'warnings' => [],
        ]);

        $empresa = Empresa::query()->firstOrFail();
        $svc = $this->app->make(EntradaConfirmacaoService::class);
        $out = $svc->confirmar($doc, $user, $empresa, [
            'itens' => [
                [
                    'n_item' => 1,
                    'estoqueavel' => true,
                    'composicao' => [['rolos' => 10, 'etiquetas_por_rolo' => 1000]],
                ],
                [
                    'n_item' => 2,
                    'estoqueavel' => true,
                    'composicao' => [
                        ['rolos' => 5, 'etiquetas_por_rolo' => 1000],
                        ['rolos' => 1, 'etiquetas_por_rolo' => 500],
                    ],
                ],
                [
                    'n_item' => 3,
                    'estoqueavel' => true,
                    'composicao' => [
                        ['rolos' => 5, 'etiquetas_por_rolo' => 1000],
                        ['rolos' => 1, 'etiquetas_por_rolo' => 550],
                    ],
                ],
            ],
        ]);

        $this->assertSame('LANCADO', $out['documento']->status);
        $this->assertSame(10, $out['itens'][0]['volumes_qtde']);
        $this->assertSame(6, $out['itens'][1]['volumes_qtde']);
        $this->assertSame(6, $out['itens'][2]['volumes_qtde']);

        $this->assertSame(22, EstoqueVolume::query()->where('status', 'DISPONIVEL')->count());
        $this->assertSame(1, Produto::query()->where('estoqueavel', true)->count());

        $produto = Produto::query()->firstOrFail();
        $saldo = \App\Models\EstoqueSaldo::query()->where('produto_id', $produto->id)->value('qtde');
        $this->assertSame('21050.000000', (string) $saldo);
    }

    public function test_confirmar_sem_composicao_permanece_flat(): void
    {
        $user = User::factory()->create();
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Ferreira Carvalho',
            'nome_fantasia' => 'FC',
            'crt' => 1,
            'uf' => 'MG',
            'municipio_ibge' => '3170206',
            'serie_nfe_default' => 1,
            'ativa' => true,
        ]);

        $doc = DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-FLAT',
            'tipo' => 'NFE',
            'chave' => str_repeat('9', 44),
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'destinatario_cnpj' => '67944764000106',
            'preview' => [
                'emitente' => ['nome' => 'RLP', 'documento' => '01423183000110', 'uf' => 'MG'],
                'itens' => [[
                    'n_item' => 1,
                    'c_prod' => 'X1',
                    'x_prod' => 'Item flat',
                    'ncm' => '39191090',
                    'u_com' => 'UN',
                    'q_com' => '100.0000',
                    'v_prod' => '10.00',
                    'estoqueavel_sugerido' => true,
                ]],
            ],
            'warnings' => [],
        ]);

        $out = $this->app->make(EntradaConfirmacaoService::class)->confirmar(
            $doc,
            $user,
            Empresa::query()->firstOrFail(),
            ['itens' => [['n_item' => 1, 'estoqueavel' => true]]],
        );

        $this->assertArrayNotHasKey('volumes_qtde', $out['itens'][0]);
        $this->assertSame(0, EstoqueVolume::query()->count());
    }

    public function test_resolver_modo_rolos_53_x_1000(): void
    {
        $produto = Produto::query()->create([
            'codigo' => 'PRD-VOL-6881',
            'descricao' => 'BOPP',
            'ncm' => '39191090',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);
        $svc = $this->app->make(EstoqueVolumeService::class);
        $r = $svc->resolverParaEntrada(
            $produto,
            'ROLOS',
            '53.0000',
            [['rolos' => 53, 'etiquetas_por_rolo' => 1000]],
            null,
            1,
        );

        $this->assertSame('ROLOS', $r['modo']);
        $this->assertSame(53, $r['n_rolos']);
        $this->assertSame('53000.000000', $r['qtde_mov']);
        $this->assertCount(53, $r['qtdes_internas']);
    }

    public function test_confirmar_entrada_nfe_6881_qcom_como_rolos(): void
    {
        $user = User::factory()->create();
        Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '67944764000106',
            'razao_social' => 'Ferreira Carvalho',
            'nome_fantasia' => 'FC',
            'crt' => 1,
            'uf' => 'MG',
            'municipio_ibge' => '3170206',
            'serie_nfe_default' => 1,
            'ativa' => true,
        ]);

        $doc = DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-6881',
            'tipo' => 'NFE',
            'chave' => '31261101423183000110550010000068811000000014',
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'destinatario_cnpj' => '67944764000106',
            'preview' => [
                'emitente' => [
                    'nome' => 'RLP ETIQUETAS',
                    'documento' => '01423183000110',
                    'uf' => 'MG',
                ],
                'itens' => [[
                    'n_item' => 1,
                    'c_prod' => '301A3G333N',
                    'x_prod' => 'BOPP BRILHO COLACRIL AC TC',
                    'ncm' => '39191090',
                    'cfop' => '5102',
                    'u_com' => 'UN',
                    'q_com' => '53.0000',
                    'v_un_com' => '92.336226',
                    'v_prod' => '4893.82',
                    'estoqueavel_sugerido' => true,
                ]],
            ],
            'warnings' => [],
        ]);

        $out = $this->app->make(EntradaConfirmacaoService::class)->confirmar(
            $doc,
            $user,
            Empresa::query()->firstOrFail(),
            [
                'itens' => [[
                    'n_item' => 1,
                    'estoqueavel' => true,
                    'qcom_significa' => 'ROLOS',
                    'composicao' => [['rolos' => 53, 'etiquetas_por_rolo' => 1000]],
                ]],
            ],
        );

        $this->assertSame('LANCADO', $out['documento']->status);
        $this->assertSame('ROLOS', $out['itens'][0]['qcom_significa']);
        $this->assertSame(53, $out['itens'][0]['volumes_qtde']);
        $this->assertSame('53000.000000', $out['itens'][0]['movimento']['qtde']);
        // vProd/53000 ≈ 0.092336
        $this->assertSame('0.092336', substr((string) $out['itens'][0]['movimento']['custo_unitario'], 0, 8));
        $this->assertSame(53, EstoqueVolume::query()->where('status', 'DISPONIVEL')->count());
    }

    public function test_texto_composicao_iguais_e_mistura(): void
    {
        $svc = $this->app->make(EstoqueVolumeService::class);

        $iguais = [
            new EstoqueVolume(['qtde' => '1000']),
            new EstoqueVolume(['qtde' => '1000']),
        ];
        $this->assertSame(
            '2 ROLOS DE 1000 ETIQUETAS CADA TOTALIZANDO 2000 ETIQUETAS',
            $svc->textoComposicao($iguais),
        );

        $mistura = [
            new EstoqueVolume(['qtde' => '1000']),
            new EstoqueVolume(['qtde' => '1000']),
            new EstoqueVolume(['qtde' => '1000']),
            new EstoqueVolume(['qtde' => '500']),
        ];
        $this->assertSame(
            '4 ROLOS SENDO 3 DE 1000 ETIQUETAS E 1 DE 500 ETIQUETAS TOTALIZANDO 3500 ETIQUETAS',
            $svc->textoComposicao($mistura),
        );

        $um = [new EstoqueVolume(['qtde' => '1000'])];
        $this->assertSame(
            '1 ROLO DE 1000 ETIQUETAS TOTALIZANDO 1000 ETIQUETAS',
            $svc->textoComposicao($um),
        );
    }
}
