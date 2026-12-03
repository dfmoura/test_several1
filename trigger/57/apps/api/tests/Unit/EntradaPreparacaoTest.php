<?php

namespace Tests\Unit;

use App\Models\DocumentoEntrada;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\ProdutoFornecedorCodigo;
use App\Models\User;
use App\Services\Entrada\EntradaPreparacaoService;
use App\Services\Produtos\ProdutoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Ignorar / reabrir / de-para — sem SEFAZ, sem MOV.
 */
class EntradaPreparacaoTest extends TestCase
{
    use RefreshDatabase;

    public function test_ignorar_e_reabrir_documento_na_caixa(): void
    {
        $user = User::factory()->create();
        $doc = DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-90001',
            'tipo' => 'NFE',
            'chave' => str_repeat('1', 44),
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'preview' => [
                'emitente' => ['nome' => 'ACME', 'documento' => '12345678000199'],
                'itens' => [],
            ],
            'warnings' => [],
        ]);

        $svc = $this->app->make(EntradaPreparacaoService::class);
        $ignored = $svc->ignorar($doc, $user);
        $this->assertSame('IGNORADO', $ignored->status);

        $reaberto = $svc->reabrir($ignored, $user);
        $this->assertSame('NA_CAIXA', $reaberto->status);
    }

    public function test_vincular_produto_existente_cria_de_para(): void
    {
        $fornecedor = Parceiro::query()->create([
            'codigo' => 'FOR-900',
            'documento' => '12345678000199',
            'nome' => 'Fornecedor Lab',
            'papel' => 'FORNECEDOR',
            'ativo' => true,
        ]);
        $produto = Produto::query()->create([
            'codigo' => 'PRD-90001',
            'descricao' => 'SKU já existente',
            'ncm' => '48114110',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'origem' => 0,
            'estoqueavel' => true,
            'ativo' => true,
        ]);

        $svc = $this->app->make(ProdutoService::class);
        $out = $svc->resolverDoItemXml(
            $fornecedor,
            [
                'n_item' => 1,
                'c_prod' => 'ABC-1',
                'x_prod' => 'Bobina',
                'ncm' => '48114110',
                'u_com' => 'UN',
            ],
            true,
            $produto->id,
        );

        $this->assertFalse($out['criado']);
        $this->assertTrue($out['vinculado']);
        $this->assertSame($produto->id, $out['produto']->id);
        $this->assertDatabaseHas('produto_fornecedor_codigos', [
            'parceiro_id' => $fornecedor->id,
            'produto_id' => $produto->id,
            'c_prod' => 'ABC-1',
        ]);
        $this->assertSame(1, ProdutoFornecedorCodigo::query()->count());
        $this->assertSame(1, Produto::query()->count());
    }
}
