<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\Produto;
use App\Models\ProdutoGrupo;
use App\Services\Comercial\PedidoService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * ORC → PED: produto_pa_id escolhido pelo substrato MP (filme × papel).
 */
class FamiliaFiscalPaPedidoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Parceiro $parceiro;

    private Produto $mpFilme;

    private Produto $mpPapel;

    private Produto $paFilme;

    private Produto $paPapel;

    protected function setUp(): void
    {
        parent::setUp();

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-PAF2',
            'razao_social' => 'PA Fiscal PED',
            'cnpj' => '22333444000192',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
        ]);

        $this->parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-PAF01',
            'razao_social' => 'CLIENTE PA FISCAL',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
            'limite_credito' => '50000.00',
        ]);

        $gFilme = ProdutoGrupo::query()->create([
            'codigo' => 'MP-FLM',
            'nome' => 'Filmes',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
        $gPapel = ProdutoGrupo::query()->create([
            'codigo' => 'MP-PAP',
            'nome' => 'Papéis',
            'familia' => 'MP',
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);

        $this->mpFilme = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-FLM-010',
            'familia' => 'MP',
            'grupo' => 'MP-FLM',
            'grupo_id' => $gFilme->id,
            'descricao_fiscal' => 'BOPP BRILHO',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);
        $this->mpPapel = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-PAP-010',
            'familia' => 'MP',
            'grupo' => 'MP-PAP',
            'grupo_id' => $gPapel->id,
            'descricao_fiscal' => 'COUCHE FOSCO',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);

        $this->paFilme = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PA-ETQ-001',
            'familia' => 'PA',
            'grupo' => 'PA-ETQ',
            'descricao_fiscal' => 'ETIQUETAS BOPP',
            'ncm' => '39191090',
            'unidade_comercial' => 'MIL',
            'unidade_interna' => 'MIL',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);
        $this->paPapel = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PA-ETQ-002',
            'familia' => 'PA',
            'grupo' => 'PA-ETQ',
            'descricao_fiscal' => 'ETIQUETAS PAPEL',
            'ncm' => '48114190',
            'unidade_comercial' => 'MIL',
            'unidade_interna' => 'MIL',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);
    }

    public function test_orc_filme_liga_pa_etq_001_no_pedido(): void
    {
        $pedido = $this->criarPedidoComPapel($this->mpFilme->id);

        $item = $pedido->itens()->with('produtoPa')->firstOrFail();
        $this->assertSame($this->paFilme->id, (int) $item->produto_pa_id);
        $this->assertSame('PA-ETQ-001', $item->produtoPa?->codigo);
        $this->assertSame('39191090', $item->produtoPa?->ncm);
    }

    public function test_orc_papel_liga_pa_etq_002_no_pedido(): void
    {
        $pedido = $this->criarPedidoComPapel($this->mpPapel->id);

        $item = $pedido->itens()->with('produtoPa')->firstOrFail();
        $this->assertSame($this->paPapel->id, (int) $item->produto_pa_id);
        $this->assertSame('PA-ETQ-002', $item->produtoPa?->codigo);
        $this->assertSame('48114190', $item->produtoPa?->ncm);
    }

    public function test_show_pedido_expoe_ncm_da_familia_fiscal(): void
    {
        $pedido = $this->criarPedidoComPapel($this->mpPapel->id);
        $payload = app(PedidoService::class)->toOut(
            $pedido->fresh(['itens.produtoPa', 'parceiro', 'orcamento']),
            true
        );

        $this->assertSame('PA-ETQ-002', $payload['itens'][0]['produto_pa']['codigo'] ?? null);
        $this->assertSame('48114190', $payload['itens'][0]['produto_pa']['ncm'] ?? null);
        $this->assertSame('ETIQUETAS PAPEL', $payload['itens'][0]['produto_pa']['descricao_fiscal'] ?? null);
    }

    private function criarPedidoComPapel(int $papelProdutoId): Pedido
    {
        $orc = Orcamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => random_int(1000, 9999),
            'codigo' => 'ORC-2026-'.str_pad((string) random_int(1, 99999), 5, '0', STR_PAD_LEFT),
            'versao' => 1,
            'parceiro_id' => $this->parceiro->id,
            'cliente_nome' => 'CLIENTE PA FISCAL',
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => 'LIBERADO',
            'input_snapshot' => [
                'necessidade' => 'PRODUCAO',
                'medida' => '50X30',
                'papel' => 'SUBSTRATO TESTE',
                'papel_produto_id' => $papelProdutoId,
                'cores' => 2,
                'acabamento' => 'VERNIZ',
                'modelos' => 1,
                'colunas' => 1,
                'etiq_por_rolo' => 1000,
                'tubete' => '3"',
            ],
            'result_snapshot' => [
                'faixas' => [[
                    'quantidade' => 1000,
                    'valor_etiqueta' => 180,
                    'valor_total' => 180,
                    'comissao_pct' => 3,
                ]],
            ],
            'aceite_faixa_index' => 0,
            'tolerancia_qtd_pct' => 20,
        ]);

        $pedido = app(PedidoService::class)->garantirDeOrcamentoLiberado($orc);
        $this->assertNotNull($pedido);

        return $pedido->fresh(['itens.produtoPa']);
    }
}
