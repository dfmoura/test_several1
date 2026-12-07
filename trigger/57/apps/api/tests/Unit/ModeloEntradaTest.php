<?php

namespace Tests\Unit;

use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\Modelo;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Services\Entrada\EntradaConfirmacaoService;
use App\Services\Entrada\EntradaPreparacaoService;
use App\Services\Produtos\ModeloService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ADR_016 / BL-026 — modelo comercial na preparação/confirmação (sem estragar SKU/MOV).
 */
class ModeloEntradaTest extends TestCase
{
    use RefreshDatabase;

    public function test_criar_modelo_novo_na_preparacao_sem_mov(): void
    {
        $doc = $this->documentoComItem();
        $svc = $this->app->make(EntradaPreparacaoService::class);

        $out = $svc->prepararItens($doc, [
            [
                'n_item' => 1,
                'estoqueavel' => true,
                'modelo_novo' => 'BOPP Brilho 30um',
            ],
        ]);

        $this->assertSame(1, Modelo::query()->count());
        $modelo = Modelo::query()->first();
        $this->assertSame('BOPP BRILHO 30UM', $modelo->nome_normalizado);
        $this->assertSame($modelo->id, $out['itens'][0]['modelo_id']);
        $this->assertTrue($out['itens'][0]['modelo_criado']);

        $produto = Produto::query()->find($out['itens'][0]['produto_id']);
        $this->assertSame($modelo->id, (int) $produto->modelo_id);
        $this->assertDatabaseCount('estoque_movimentos', 0);
    }

    public function test_segunda_nf_reutiliza_modelo_por_nome_normalizado(): void
    {
        $existente = Modelo::query()->create([
            'codigo' => 'MOD-00001',
            'nome' => 'BOPP Fosco',
            'nome_normalizado' => 'BOPP FOSCO',
            'ativo' => true,
        ]);

        $svc = $this->app->make(ModeloService::class);
        $resolved = $svc->resolver(null, '  bopp   fosco  ');

        $this->assertNotNull($resolved);
        $this->assertFalse($resolved['criado']);
        $this->assertSame($existente->id, $resolved['modelo']->id);
        $this->assertSame(1, Modelo::query()->count());
    }

    public function test_vincular_modelo_existente_por_id_no_confirm(): void
    {
        $user = User::factory()->create();
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-1',
            'cnpj' => '12345678000199',
            'razao_social' => 'EMP Lab',
            'nome_fantasia' => 'Lab',
            'crt' => 1,
            'uf' => 'SP',
            'municipio_ibge' => '3550308',
            'serie_nfe_default' => 1,
            'ativa' => true,
        ]);
        $modelo = Modelo::query()->create([
            'codigo' => 'MOD-00009',
            'nome' => 'Hot Stamping',
            'nome_normalizado' => 'HOT STAMPING',
            'ativo' => true,
        ]);
        $doc = $this->documentoComItem();

        $out = $this->app->make(EntradaConfirmacaoService::class)->confirmar(
            $doc,
            $user,
            $empresa,
            [
                'itens' => [
                    [
                        'n_item' => 1,
                        'estoqueavel' => true,
                        'modelo_id' => $modelo->id,
                    ],
                ],
            ],
        );

        $this->assertSame($modelo->id, $out['itens'][0]['modelo_id']);
        $this->assertFalse($out['itens'][0]['modelo_criado']);
        $produto = Produto::query()->find($out['itens'][0]['produto_id']);
        $this->assertSame($modelo->id, (int) $produto->modelo_id);
        $this->assertDatabaseCount('estoque_movimentos', 1);
        $this->assertSame(1, Modelo::query()->count());
    }

    public function test_sem_modelo_nao_altera_sku_legado(): void
    {
        $fornecedor = Parceiro::query()->create([
            'codigo' => 'FOR-801',
            'documento' => '11222333000181',
            'nome' => 'Fornecedor',
            'papel' => 'FORNECEDOR',
            'ativo' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-80101',
            'descricao' => 'SKU legado sem modelo',
            'ncm' => '48114110',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
            'modelo_id' => null,
        ]);

        $svc = $this->app->make(ModeloService::class);
        $this->assertNull($svc->resolver(null, null));
        $this->assertNull($produto->fresh()->modelo_id);
        $this->assertSame(0, Modelo::query()->count());
        $this->assertDatabaseHas('produtos', ['id' => $produto->id, 'modelo_id' => null]);
        $this->assertDatabaseHas('parceiros', ['id' => $fornecedor->id]);
    }

    /**
     * Fixture 6863: mesmo cProd em 3 linhas — modelo só no item 1 não vaza para 2/3.
     */
    public function test_modelo_no_item_1_nao_vaza_para_outros_mesmo_cprod(): void
    {
        $doc = $this->documentoMultiItemMesmoCProd();
        $svc = $this->app->make(EntradaPreparacaoService::class);

        $out = $svc->prepararItens($doc, [
            ['n_item' => 1, 'estoqueavel' => true, 'modelo_novo' => 'HYPE DRINK AMORA'],
            ['n_item' => 2, 'estoqueavel' => true],
            ['n_item' => 3, 'estoqueavel' => true],
        ]);

        $byItem = collect($out['itens'])->keyBy('n_item');
        $this->assertNotNull($byItem[1]['modelo_id']);
        $this->assertNull($byItem[2]['modelo_id']);
        $this->assertNull($byItem[3]['modelo_id']);
        $this->assertSame($byItem[1]['produto_id'], $byItem[2]['produto_id']);
        $this->assertSame($byItem[1]['produto_id'], $byItem[3]['produto_id']);

        $produto = Produto::query()->find($byItem[1]['produto_id']);
        $this->assertSame($byItem[1]['modelo_id'], (int) $produto->modelo_id);

        $conf = $svc->conferencia($out['documento']);
        $confBy = collect($conf['itens'])->keyBy('n_item');
        $this->assertTrue($confBy[1]['modelo_da_preparacao']);
        $this->assertTrue($confBy[2]['modelo_da_preparacao']);
        $this->assertTrue($confBy[3]['modelo_da_preparacao']);
        $this->assertSame($byItem[1]['modelo_id'], $confBy[1]['modelo_sugerido_id']);
        $this->assertNull($confBy[2]['modelo_sugerido_id']);
        $this->assertNull($confBy[3]['modelo_sugerido_id']);
    }

    /**
     * Mesmo SKU na NF: modelos distintos por linha; SKU fica com o 1º; prep preserva cada um.
     */
    public function test_modelos_distintos_mesmo_cprod_preserva_por_item(): void
    {
        $doc = $this->documentoMultiItemMesmoCProd();
        $svc = $this->app->make(EntradaPreparacaoService::class);

        $out = $svc->prepararItens($doc, [
            ['n_item' => 1, 'estoqueavel' => true, 'modelo_novo' => 'HYPE DRINK AMORA'],
            ['n_item' => 2, 'estoqueavel' => true, 'modelo_novo' => 'HYPE DRINK ABACAXI'],
            ['n_item' => 3, 'estoqueavel' => true, 'modelo_novo' => 'HYPE DRINK LIMAO'],
        ]);

        $byItem = collect($out['itens'])->keyBy('n_item');
        $this->assertSame(3, Modelo::query()->count());
        $this->assertNotSame($byItem[1]['modelo_id'], $byItem[2]['modelo_id']);
        $this->assertNotSame($byItem[2]['modelo_id'], $byItem[3]['modelo_id']);
        $this->assertSame($byItem[1]['produto_id'], $byItem[2]['produto_id']);

        $produto = Produto::query()->find($byItem[1]['produto_id']);
        $this->assertSame($byItem[1]['modelo_id'], (int) $produto->modelo_id);
        $this->assertDatabaseCount('estoque_movimentos', 0);
    }

    /** Confirmação grava modelo distinto em cada volume (mesmo SKU). */
    public function test_confirm_grava_modelo_nos_volumes_por_item(): void
    {
        $user = User::factory()->create();
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-VOL-MOD',
            'cnpj' => '12345678000199',
            'razao_social' => 'EMP Lab',
            'nome_fantasia' => 'Lab',
            'crt' => 1,
            'uf' => 'SP',
            'municipio_ibge' => '3550308',
            'serie_nfe_default' => 1,
            'ativa' => true,
        ]);
        $doc = $this->documentoMultiItemMesmoCProd();

        $out = $this->app->make(EntradaConfirmacaoService::class)->confirmar(
            $doc,
            $user,
            $empresa,
            [
                'itens' => [
                    [
                        'n_item' => 1,
                        'estoqueavel' => true,
                        'modelo_novo' => 'HYPE DRINK AMORA',
                        'qcom_significa' => 'ETIQUETAS',
                        'composicao' => [['rolos' => 1, 'etiquetas_por_rolo' => 10000]],
                    ],
                    [
                        'n_item' => 2,
                        'estoqueavel' => true,
                        'modelo_novo' => 'HYPE DRINK ABACAXI',
                        'qcom_significa' => 'ETIQUETAS',
                        'composicao' => [['rolos' => 1, 'etiquetas_por_rolo' => 5500]],
                    ],
                    [
                        'n_item' => 3,
                        'estoqueavel' => true,
                        'modelo_novo' => 'HYPE DRINK LIMAO',
                        'qcom_significa' => 'ETIQUETAS',
                        'composicao' => [['rolos' => 1, 'etiquetas_por_rolo' => 5550]],
                    ],
                ],
            ],
        );

        $byItem = collect($out['itens'])->keyBy('n_item');
        $this->assertSame('HYPE DRINK AMORA', $byItem[1]['modelo_nome']);
        $this->assertSame('HYPE DRINK ABACAXI', $byItem[2]['modelo_nome']);
        $this->assertSame('HYPE DRINK LIMAO', $byItem[3]['modelo_nome']);

        $vols = \App\Models\EstoqueVolume::query()
            ->where('documento_entrada_id', $out['documento']->id)
            ->orderBy('n_item')
            ->get();
        $this->assertCount(3, $vols);
        $this->assertSame((int) $byItem[1]['modelo_id'], (int) $vols[0]->modelo_id);
        $this->assertSame((int) $byItem[2]['modelo_id'], (int) $vols[1]->modelo_id);
        $this->assertSame((int) $byItem[3]['modelo_id'], (int) $vols[2]->modelo_id);
        $this->assertSame((int) $vols[0]->produto_id, (int) $vols[1]->produto_id);
    }

    private function documentoComItem(): DocumentoEntrada
    {
        return DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-80101',
            'tipo' => 'NFE',
            'chave' => str_repeat('8', 44),
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'numero' => '801',
            'serie' => '1',
            'emitente_cnpj' => '11222333000181',
            'emitente_nome' => 'Fornecedor Lab',
            'destinatario_cnpj' => '12345678000199',
            'valor_total' => '100.00',
            'preview' => [
                'emitente' => [
                    'nome' => 'Fornecedor Lab',
                    'documento' => '11222333000181',
                    'uf' => 'SP',
                ],
                'itens' => [
                    [
                        'n_item' => 1,
                        'c_prod' => 'MOD-ITEM-1',
                        'x_prod' => 'Bobina teste',
                        'ncm' => '48114110',
                        'u_com' => 'UN',
                        'q_com' => '10',
                        'v_prod' => '100.00',
                        'estoqueavel_sugerido' => true,
                    ],
                ],
                'estoque' => ['auto' => false, 'mensagem' => 'Aguardando'],
            ],
            'warnings' => [],
        ]);
    }

    /** Espelho mínimo da NF 6863: 3 det · mesmo cProd. */
    private function documentoMultiItemMesmoCProd(): DocumentoEntrada
    {
        $itens = [];
        foreach ([1, 2, 3] as $n) {
            $itens[] = [
                'n_item' => $n,
                'c_prod' => '301A3G333N',
                'x_prod' => 'BOPP BRILHO COLACRIL AC TC',
                'ncm' => '48211000',
                'u_com' => 'UN',
                'q_com' => $n === 1 ? '10000' : ($n === 2 ? '5500' : '5550'),
                'v_prod' => '100.00',
                'estoqueavel_sugerido' => true,
            ];
        }

        return DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-6863',
            'tipo' => 'NFE',
            'chave' => str_repeat('6', 44),
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'numero' => '6863',
            'serie' => '1',
            'emitente_cnpj' => '01423183000110',
            'emitente_nome' => 'RLP Lab',
            'destinatario_cnpj' => '12345678000199',
            'valor_total' => '300.00',
            'preview' => [
                'emitente' => [
                    'nome' => 'RLP Lab',
                    'documento' => '01423183000110',
                    'uf' => 'MG',
                ],
                'itens' => $itens,
                'estoque' => ['auto' => false, 'mensagem' => 'Aguardando'],
            ],
            'warnings' => [],
        ]);
    }
}
