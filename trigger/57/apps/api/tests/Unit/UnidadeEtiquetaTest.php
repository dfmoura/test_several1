<?php

namespace Tests\Unit;

use App\Models\AuditoriaEvento;
use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\EstoqueVolume;
use App\Models\Faturamento;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\User;
use App\Models\Venda;
use App\Services\Entrada\EntradaConfirmacaoService;
use App\Services\Fiscal\NfeSaidaService;
use App\Services\Fiscal\Sefaz\NfeXmlBuilderLite;
use App\Services\Produtos\ProdutoService;
use App\Services\Vendas\VendaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * ADR_015 — etiquetas em UN do estoque à NF-e.
 */
class UnidadeEtiquetaTest extends TestCase
{
    use RefreshDatabase;

    public function test_entrada_em_rl_com_rolos_vira_un_e_mantem_quantidades(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();

        $out = app(EntradaConfirmacaoService::class)->confirmar(
            $this->entrada('RL', '10.0000', '630.00'),
            $user,
            $empresa,
            ['itens' => [[
                'n_item' => 1,
                'estoqueavel' => true,
                'qcom_significa' => 'ROLOS',
                'composicao' => [['rolos' => 10, 'etiquetas_por_rolo' => 1000]],
            ]]],
        );

        $produto = Produto::query()->firstOrFail();
        $this->assertSame('UN', $produto->unidade_comercial);
        $this->assertSame('UN', $produto->unidade_interna);
        $this->assertSame('1.000000', (string) $produto->fator_conversao);
        $this->assertSame('10000.000000', $out['itens'][0]['movimento']['qtde']);
        $this->assertSame('0.063000', $out['itens'][0]['movimento']['custo_unitario']);
        $this->assertSame('Rolo 1000 UN', EstoqueVolume::query()->value('observacao'));
        $this->assertSame('RL', $out['documento']->preview['itens'][0]['u_com']);
        $this->assertTrue(AuditoriaEvento::query()->where('acao', 'produto.unidade_etiqueta')->exists());
    }

    public function test_entrada_sem_rolos_preserva_unidade_do_fornecedor(): void
    {
        $user = User::factory()->create();
        $empresa = $this->empresa();

        app(EntradaConfirmacaoService::class)->confirmar(
            $this->entrada('L', '40.0000', '240.00'),
            $user,
            $empresa,
            ['itens' => [['n_item' => 1, 'estoqueavel' => true]]],
        );

        $this->assertSame('L', Produto::query()->value('unidade_comercial'));
    }

    public function test_comando_normaliza_so_sku_com_rolos(): void
    {
        $comRolo = $this->produto('PRD-A', 'RL');
        $semRolo = $this->produto('PRD-B', 'RL');
        EstoqueSaldo::query()->create(['produto_id' => $comRolo->id, 'qtde' => '1000', 'custo_medio' => '0.06']);
        $vol = EstoqueVolume::query()->create([
            'codigo' => 'VOL-A', 'produto_id' => $comRolo->id, 'qtde' => '1000',
            'status' => 'DISPONIVEL', 'observacao' => 'Rolo 1000 RL',
        ]);

        $this->artisan('produtos:unidade-etiqueta')->assertSuccessful();
        $this->assertSame('RL', $comRolo->fresh()->unidade_comercial);

        $this->artisan('produtos:unidade-etiqueta --aplicar')->assertSuccessful();
        $this->assertSame('UN', $comRolo->fresh()->unidade_comercial);
        $this->assertSame('RL', $semRolo->fresh()->unidade_comercial);
        $this->assertSame('Rolo 1000 UN', $vol->fresh()->observacao);
        $this->assertSame('1000.000000', (string) EstoqueSaldo::query()->value('qtde'));

        $this->expectException(ValidationException::class);
        app(ProdutoService::class)->atualizar($comRolo->fresh(), ['unidade_comercial' => 'RL']);
    }

    public function test_emissao_barra_rl_e_danfe_preserva_unidade_autorizada(): void
    {
        Storage::fake('local');
        config(['literp.permitir_autorizacao_lab' => true]);
        $user = User::factory()->create();
        $empresa = $this->empresa();
        $cliente = $this->cliente();
        $produto = $this->produto('PRD-C', 'RL');
        EstoqueSaldo::query()->create(['produto_id' => $produto->id, 'qtde' => '2000', 'custo_medio' => '0.06']);
        $vol = EstoqueVolume::query()->create([
            'codigo' => 'VOL-C', 'produto_id' => $produto->id, 'qtde' => '1000', 'status' => 'DISPONIVEL',
        ]);
        $venda = app(VendaService::class)->criar([
            'parceiro_id' => $cliente->id,
            'tipo_entrega' => Venda::ENTREGA_RETIRAR,
            'itens' => [['produto_id' => $produto->id, 'preco_unitario' => '0.15', 'volume_ids' => [$vol->id]]],
        ], $user);
        $fat = Faturamento::query()->create([
            'codigo' => 'FAT-U', 'venda_id' => $venda->id, 'parceiro_id' => $cliente->id,
            'status' => 'CONFIRMADO', 'total' => $venda->total, 'parcelas' => 1, 'dias_primeira' => 0,
            'confirmado_em' => now(), 'confirmado_by' => $user->id,
        ]);
        $fat->dfs()->create(['codigo' => 'DFS-U', 'tipo' => 'NFE', 'status' => 'PLANEJADO', 'ambiente' => 'local']);

        $svc = app(NfeSaidaService::class);
        try {
            $svc->emitir($fat->fresh(), $user, 'lab_oficial');
            $this->fail('Emissão com RL deveria ser barrada.');
        } catch (ValidationException $e) {
            $this->assertArrayHasKey('unidade', $e->errors());
        }
        $this->assertSame('PLANEJADO', $fat->dfs()->first()->status);

        // Nota legada autorizada em RL.
        $xmlLegado = app(NfeXmlBuilderLite::class)->montar($empresa, $cliente, $fat->fresh(), ['serie' => 1, 'numero' => 52], 2)['xml'];
        $this->assertStringContainsString('<uCom>RL</uCom>', $xmlLegado);
        Storage::disk('local')->put('saidas/DFS-U.xml', $xmlLegado);
        $dfs = $fat->dfs()->first();
        $dfs->forceFill([
            'status' => 'AUTORIZADO', 'numero' => 52, 'serie' => 1, 'chave_acesso' => str_repeat('1', 44),
            'autorizado_em' => now(),
            'payload_preview' => ['origem' => 'SEFAZ', 'protocolo' => '1', 'xml_path' => 'saidas/DFS-U.xml'],
        ])->save();

        $this->artisan('produtos:unidade-etiqueta --aplicar')->assertSuccessful();

        $dto = $svc->danfeParaExibicao($fat->fresh());
        $this->assertSame('RL', $dto['itens'][0]['unidade']);

        $xmlNovo = app(NfeXmlBuilderLite::class)->montar($empresa, $cliente, $fat->fresh(), ['serie' => 1, 'numero' => 60], 2)['xml'];
        $this->assertStringContainsString('<uCom>UN</uCom><qCom>1000.0000</qCom><vUnCom>0.1500000000</vUnCom><vProd>150.00</vProd>', $xmlNovo);
    }

    private function entrada(string $uCom, string $qCom, string $vProd): DocumentoEntrada
    {
        return DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-U',
            'tipo' => 'NFE',
            'chave' => str_repeat('7', 44),
            'status' => 'NA_CAIXA',
            'origem' => 'UPLOAD',
            'destinatario_cnpj' => '67944764000106',
            'preview' => [
                'emitente' => ['nome' => 'FORNECEDOR', 'documento' => '01423183000110', 'uf' => 'MG'],
                'itens' => [[
                    'n_item' => 1, 'c_prod' => 'X1', 'x_prod' => 'ITEM', 'ncm' => '39191090',
                    'u_com' => $uCom, 'q_com' => $qCom, 'v_prod' => $vProd, 'estoqueavel_sugerido' => true,
                ]],
            ],
            'warnings' => [],
        ]);
    }

    private function empresa(): Empresa
    {
        return Empresa::query()->create([
            'codigo' => 'EMP-1', 'cnpj' => '67944764000106', 'razao_social' => 'Lab Ltda',
            'nome_fantasia' => 'Lab', 'crt' => 1, 'ie' => '123456789', 'cep' => '38400440',
            'logradouro' => 'Rua A', 'numero' => '100', 'bairro' => 'Centro',
            'municipio' => 'Uberlandia', 'municipio_ibge' => '3170206', 'uf' => 'MG', 'ativa' => true,
        ]);
    }

    private function cliente(): Parceiro
    {
        return Parceiro::query()->create([
            'codigo' => 'CLI-U', 'documento' => '52998224725', 'nome' => 'Cliente', 'email' => 'cliente@test.local', 'papel' => 'CLIENTE',
            'ativo' => true, 'uf' => 'RJ', 'cep' => '20040002', 'logradouro' => 'Av Rio', 'numero' => '1',
            'bairro' => 'Centro', 'municipio' => 'Rio de Janeiro', 'municipio_ibge' => '3304557', 'ind_ie_dest' => 9,
        ]);
    }

    private function produto(string $codigo, string $unidade): Produto
    {
        return Produto::query()->create([
            'codigo' => $codigo, 'descricao' => 'BOPP', 'ncm' => '39191090',
            'unidade_comercial' => $unidade, 'unidade_interna' => $unidade, 'fator_conversao' => '1',
            'origem' => 0, 'csosn' => '102', 'cfop_saida_padrao' => '5102', 'estoqueavel' => true, 'ativo' => true,
        ]);
    }
}
