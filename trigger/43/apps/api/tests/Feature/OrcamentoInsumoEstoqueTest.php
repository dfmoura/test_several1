<?php

namespace Tests\Feature;

use App\Models\Empresa;
use App\Models\EstoqueSaldo;
use App\Models\OrcCatalogoAcabamento;
use App\Models\OrcCatalogoPapel;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\ProdutoGrupo;
use App\Models\User;
use App\Services\Comercial\Orcamento\OrcamentoCatalogo;
use App\Services\Comercial\Orcamento\OrcamentoCatalogoAdminService;
use App\Services\Comercial\Orcamento\OrcamentoInsumoEstoque;
use App\Services\Producao\OpBomDeriver;
use App\Support\OrcamentoValidationRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Validator;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class OrcamentoInsumoEstoqueTest extends TestCase
{
    use RefreshDatabase;

    public function test_lista_papel_ativo_mesmo_sem_saldo_e_prioriza_com_estoque(): void
    {
        Permission::findOrCreate('orcamento.ler', 'web');
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS1',
            'razao_social' => 'Insumo ORC',
            'cnpj' => '00000000000191',
            'situacao' => 'ATIVA',
        ]);
        $user = User::query()->create([
            'codigo' => 'USR-INS1',
            'name' => 'Comercial',
            'email' => 'insumo.orc@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $empresa->id,
        ]);
        $user->givePermissionTo('orcamento.ler');
        $user->empresas()->attach($empresa->id);

        $papel = $this->grupo('MP-PAP', 'Papéis', 'MP');
        $lam = $this->grupo('MP-LAM', 'Laminação', 'MP');
        $comSaldo = $this->produto($empresa, 'MP-PAP-010', 'MP', $papel->id, 'PAPEL COUCHE 20G AUTOADESIVO FASSON');
        $semSaldo = $this->produto($empresa, 'MP-PAP-011', 'MP', $papel->id, 'PAPEL TERMICO AUTOADESIVO');
        $this->produto($empresa, 'MP-LAM-003', 'MP', $lam->id, 'LAMINACAO FOSCA');
        $this->saldo($empresa, $comSaldo, '12');

        Sanctum::actingAs($user);
        $res = $this->withHeader('X-Empresa-Id', (string) $empresa->id)
            ->getJson('/api/v1/orcamentos/insumos?slot=papel');

        $res->assertOk();
        $codigos = collect($res->json('data'))->pluck('codigo')->all();
        $this->assertSame(['MP-PAP-010', 'MP-PAP-011'], $codigos);
        $this->assertContains($semSaldo->codigo, $codigos);
        $this->assertSame('COUCHE FASSON 20G', $res->json('data.0.tarifa'));
        $this->assertSame('12.0000', $res->json('data.0.saldo'));
        $this->assertSame('0', $res->json('data.1.saldo'));
    }

    public function test_aplica_papel_sem_saldo_quando_ha_preco_no_catalogo(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS0',
            'razao_social' => 'Insumo 0',
            'cnpj' => '00000000000018',
            'situacao' => 'ATIVA',
        ]);
        $papel = $this->grupo('MP-PAP', 'Papéis', 'MP');
        $produto = $this->produto($empresa, 'MP-PAP-099', 'MP', $papel->id, 'PAPEL COUCHE 20G AUTOADESIVO FASSON');

        OrcCatalogoPapel::query()->create([
            'empresa_id' => $empresa->id,
            'produto_id' => $produto->id,
            'nome' => 'MP-PAP-099',
            'grupo_id' => $papel->id,
            'preco_m2' => 3.5,
            'ativo' => true,
            'ordem' => 1,
        ]);

        $out = app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
            'papel_produto_id' => $produto->id,
        ]);

        $this->assertSame($produto->id, $out['papel_produto_id']);
        $this->assertSame('PAPEL COUCHE 20G AUTOADESIVO FASSON', $out['papel']);
    }

    public function test_acabamento_cold_com_verniz_usa_tarifa_combinada(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS2',
            'razao_social' => 'Insumo 2',
            'cnpj' => '00000000000272',
            'situacao' => 'ATIVA',
        ]);
        $cld = $this->grupo('MP-CLD', 'Cold', 'MP');
        $produto = $this->produto($empresa, 'MP-CLD-001', 'MP', $cld->id, 'FOIL COLD OURO');
        $this->saldo($empresa, $produto, '4');

        $out = app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
            'acabamento' => 'FOIL COLD OURO',
            'acabamento_produto_id' => $produto->id,
            'acabamento_complemento' => 'VERNIZ',
        ]);

        $this->assertSame('FOIL COLD OURO + VERNIZ', $out['acabamento']);
        $this->assertSame('COLD STAMP + VERNIZ', $out['acabamento_tarifa']);
        $this->assertTrue($out['acabamento_tarifa_composta']);

        $cat = OrcamentoCatalogo::load();
        $this->assertEqualsWithDelta(3.5, $cat->precoAcabamentoEfetivo($out), 0.0001);
    }

    /** O valor editado na tela (nome antigo) é o que passa a valer no cálculo. */
    public function test_migracao_unifica_a_tarifa_cold_com_verniz(): void
    {
        $nova = Empresa::query()->create([
            'codigo' => 'EMP-TAR1', 'razao_social' => 'Tarifa 1', 'cnpj' => '00000000000191', 'situacao' => 'ATIVA',
        ]);
        $soAntiga = Empresa::query()->create([
            'codigo' => 'EMP-TAR2', 'razao_social' => 'Tarifa 2', 'cnpj' => '00000000000272', 'situacao' => 'ATIVA',
        ]);
        $linha = fn (?int $empresaId, string $nome, float $preco, float $perda = 2) => OrcCatalogoAcabamento::query()->create([
            'empresa_id' => $empresaId, 'nome' => $nome, 'preco_m2' => $preco, 'perda_m2' => $perda, 'ativo' => true, 'ordem' => 1,
        ]);
        OrcCatalogoAcabamento::query()->whereIn('nome', ['COLD STAMP +VERNIZ', 'COLD STAMP + VERNIZ'])->delete();
        $linha($nova->id, 'COLD STAMP +VERNIZ', 4.2, 0);
        $linha($nova->id, 'COLD STAMP + VERNIZ', 3.5, 5);
        $linha($soAntiga->id, 'COLD STAMP +VERNIZ', 5.1);
        $linha(null, 'COLD STAMP +VERNIZ', 3.7);

        $migracao = require database_path('migrations/2026_12_23_150000_unifica_tarifa_cold_stamp_verniz.php');
        $migracao->up();
        $migracao->up();

        foreach ([[$nova->id, 4.2], [$soAntiga->id, 5.1], [null, 3.7]] as [$empresaId, $preco]) {
            $ativas = OrcCatalogoAcabamento::query()
                ->where('empresa_id', $empresaId)
                ->where('nome', 'like', 'COLD STAMP%VERNIZ')
                ->where('ativo', true)
                ->get();
            $this->assertSame(['COLD STAMP + VERNIZ'], $ativas->pluck('nome')->all());
            $this->assertEqualsWithDelta($preco, (float) $ativas->first()->preco_m2, 0.0001);
        }
        $this->assertSame(3, OrcCatalogoAcabamento::query()->where('nome', 'COLD STAMP +VERNIZ')->count());
        $cat = OrcamentoCatalogo::load(null, $nova->id);
        $this->assertEqualsWithDelta(4.2, $cat->acabamentos['COLD STAMP + VERNIZ'], 0.0001);
        $this->assertEqualsWithDelta(5.0, $cat->perdaAcabamento['COLD STAMP + VERNIZ'], 0.0001);
    }

    public function test_laminacao_mais_verniz_soma_a_tarifa(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS3',
            'razao_social' => 'Insumo 3',
            'cnpj' => '00000000000353',
            'situacao' => 'ATIVA',
        ]);
        $lam = $this->grupo('MP-LAM', 'Laminação', 'MP');
        $produto = $this->produto($empresa, 'MP-LAM-003', 'MP', $lam->id, 'LAMINACAO FOSCA');
        $this->saldo($empresa, $produto, '8');

        $out = app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
            'acabamento_produto_id' => $produto->id,
            'acabamento_complemento' => 'VERNIZ',
        ]);

        $this->assertSame('LAMINAÇÃO FOSCA', $out['acabamento_tarifa']);
        $this->assertFalse($out['acabamento_tarifa_composta']);
        $cat = OrcamentoCatalogo::load();
        $this->assertEqualsWithDelta(3.1, $cat->precoAcabamentoEfetivo($out), 0.0001);
        $this->assertEqualsWithDelta(5.0, $cat->perdaAcabEfetiva($out), 0.0001);
    }

    public function test_verniz_localizado_segue_o_verniz_em_preco_e_perda(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS8',
            'razao_social' => 'Insumo 8',
            'cnpj' => '00000000000868',
            'situacao' => 'ATIVA',
        ]);
        app(OrcamentoCatalogoAdminService::class)->seedFromJson(null, false, $empresa->id);
        OrcCatalogoAcabamento::query()
            ->where('empresa_id', $empresa->id)
            ->where('nome', 'VERNIZ')
            ->update(['preco_m2' => 0.45]);
        $lam = $this->grupo('MP-LAM', 'Laminação', 'MP');
        $cld = $this->grupo('MP-CLD', 'Cold', 'MP');
        $fosca = $this->produto($empresa, 'MP-LAM-003', 'MP', $lam->id, 'LAMINACAO FOSCA');
        $cold = $this->produto($empresa, 'MP-CLD-001', 'MP', $cld->id, 'FOIL COLD OURO');
        $coldComPreco = $this->produto($empresa, 'MP-CLD-002', 'MP', $cld->id, 'FOIL COLD PRATA');
        OrcCatalogoAcabamento::query()->create([
            'empresa_id' => $empresa->id,
            'produto_id' => $coldComPreco->id,
            'nome' => 'MP-CLD-002',
            'grupo_id' => $cld->id,
            'preco_m2' => 4.1,
            'preco_cola_m2' => 9.9,
            'perda_m2' => 6,
            'ativo' => true,
            'ordem' => 1,
        ]);

        $casos = [
            [null, '', 0.45, 0.0],
            [$fosca->id, 'LAMINACAO FOSCA + ', 3.25, 5.0],
            [$cold->id, 'FOIL COLD OURO + ', 3.5, 5.0],
            [$coldComPreco->id, 'FOIL COLD PRATA + ', 4.1, 6.0],
        ];
        foreach ($casos as [$produtoId, $prefixo, $preco, $perda]) {
            foreach (['VERNIZ', 'VERNIZ LOCALIZADO'] as $comp) {
                $out = app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
                    'acabamento' => 'SEM ACABAMENTO',
                    'acabamento_produto_id' => $produtoId,
                    'acabamento_complemento' => $comp,
                ]);
                $cat = OrcamentoCatalogo::load(null, $empresa->id);

                $this->assertSame($prefixo.$comp, $out['acabamento']);
                $this->assertSame($comp, $out['acabamento_complemento']);
                $this->assertEqualsWithDelta($preco, $cat->precoAcabamentoEfetivo($out), 0.0001, $prefixo.$comp);
                $this->assertEqualsWithDelta($perda, $cat->perdaAcabEfetiva($out), 0.0001, $prefixo.$comp);
            }
        }
    }

    public function test_validacao_aceita_verniz_localizado_e_recusa_desconhecido(): void
    {
        $regras = ['acabamento_complemento' => OrcamentoValidationRules::calcularRules([])['acabamento_complemento']];

        foreach (['VERNIZ', 'VERNIZ LOCALIZADO', 'COLA', null] as $comp) {
            $this->assertTrue(Validator::make(['acabamento_complemento' => $comp], $regras)->passes(), (string) $comp);
        }
        $this->assertFalse(Validator::make(['acabamento_complemento' => 'OUTRO'], $regras)->passes());
    }

    public function test_op_do_verniz_localizado_usa_o_grupo_do_verniz(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS9',
            'razao_social' => 'Insumo 9',
            'cnpj' => '00000000000949',
            'situacao' => 'ATIVA',
        ]);
        $grupo = $this->grupo('MP-TIN', 'Tintas e vernizes', 'MP');
        OrcCatalogoAcabamento::query()->create([
            'empresa_id' => $empresa->id,
            'nome' => 'VERNIZ',
            'grupo_id' => $grupo->id,
            'preco_m2' => 0.3,
            'perda_m2' => 0,
            'ativo' => true,
            'ordem' => 1,
        ]);
        $item = new PedidoItem([
            'especificacao' => [
                'acabamento' => 'VERNIZ LOCALIZADO',
                'faixa' => ['m2' => 10, 'perda_acerto' => 1],
            ],
        ]);

        $diag = app(OpBomDeriver::class)->diagnostico($empresa, new Pedido(['snapshot' => ['input' => []]]), $item);
        $linha = collect($diag['linhas'])->firstWhere('componente', 'ACABAMENTO');
        $guia = collect($diag['guia'])->firstWhere('componente', 'ACABAMENTO');

        $this->assertSame($grupo->id, $linha['grupo_id']);
        $this->assertSame('VERNIZ LOCALIZADO', $linha['origem_texto']);
        $this->assertSame('VERNIZ LOCALIZADO', $guia['origem_texto']);
    }

    public function test_op_usa_o_sku_escolhido_no_orcamento(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS4',
            'razao_social' => 'Insumo 4',
            'cnpj' => '00000000000434',
            'situacao' => 'ATIVA',
        ]);
        $filme = $this->grupo('MP-FLM', 'Filmes', 'MP');
        $produto = $this->produto($empresa, 'MP-FLM-001', 'MP', $filme->id, 'BOPP BRILHO AUTOADESIVO COLACRIL BXT');
        $pedido = new Pedido([
            'snapshot' => ['input' => [], 'faixa' => []],
        ]);
        $item = new PedidoItem([
            'especificacao' => [
                'papel' => 'BOPP BRILHO AUTOADESIVO COLACRIL BXT',
                'papel_produto_id' => $produto->id,
                'faixa' => ['m2' => 15, 'metragem' => 100, 'rolos' => 1],
            ],
        ]);

        $diag = app(OpBomDeriver::class)->diagnostico($empresa, $pedido, $item);
        $papel = collect($diag['linhas'])->firstWhere('componente', 'PAPEL');
        $this->assertSame($produto->id, $papel['produto_id']);
        $this->assertSame(0, bccomp((string) $papel['qtde'], '15', 4));
    }

    public function test_laminacao_com_cola_nao_tem_tarifa(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS5',
            'razao_social' => 'Insumo 5',
            'cnpj' => '00000000000515',
            'situacao' => 'ATIVA',
        ]);
        $lam = $this->grupo('MP-LAM', 'Laminação', 'MP');
        $produto = $this->produto($empresa, 'MP-LAM-002', 'MP', $lam->id, 'LAMINACAO BRILHO');
        $this->saldo($empresa, $produto, '3');

        $this->expectException(\Illuminate\Validation\ValidationException::class);
        app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
            'acabamento_produto_id' => $produto->id,
            'acabamento_complemento' => 'COLA',
        ]);
    }

    public function test_papel_ambiguo_nao_herda_familia_e_preco_do_sku_vence(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS6',
            'razao_social' => 'Insumo 6',
            'cnpj' => '00000000000604',
            'situacao' => 'ATIVA',
        ]);
        $filme = $this->grupo('MP-FLM', 'Filmes', 'MP');
        $produto = $this->produto($empresa, 'MP-FLM-001', 'MP', $filme->id, 'BOPP BRILHO AUTOADESIVO COLACRIL BXT');
        $this->saldo($empresa, $produto, '10');

        try {
            app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
                'papel_produto_id' => $produto->id,
            ]);
            $this->fail('Papel ambíguo deveria exigir R$/m².');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertStringContainsString('ainda não tem preço', $e->errors()['papel'][0]);
        }

        $row = OrcCatalogoPapel::query()->where('empresa_id', $empresa->id)->where('produto_id', $produto->id)->first();
        $this->assertNotNull($row);
        $this->assertNull($row->preco_m2);

        $row->preco_m2 = 4.2;
        $row->save();

        $out = app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
            'papel_produto_id' => $produto->id,
        ]);
        $cat = OrcamentoCatalogo::load(null, $empresa->id);
        $this->assertEqualsWithDelta(4.2, $cat->precoPapelEfetivo($out), 0.0001);
    }

    public function test_polegada_do_tubete(): void
    {
        $this->assertSame('1"', OrcamentoInsumoEstoque::polegada('TUBETE 1"'));
        $this->assertSame('1" 1/2', OrcamentoInsumoEstoque::polegada('TUBETE 1 1/2'));
        $this->assertSame('3"', OrcamentoInsumoEstoque::polegada('EMB TUBETE 3 POLEGADAS'));
    }

    public function test_orc_tubete_fica_so_na_polegada_sem_sku(): void
    {
        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-INS7',
            'razao_social' => 'Insumo 7',
            'cnpj' => '00000000000787',
            'situacao' => 'ATIVA',
        ]);
        $emb = $this->grupo('EMB-TUB', 'Tubetes', 'EMB');
        $sku = $this->produto($empresa, 'EMB-TUB-001', 'EMB', $emb->id, 'TUBETE 3" 100MM C/LOGO');
        $this->saldo($empresa, $sku, '50');

        $out = app(OrcamentoInsumoEstoque::class)->aplicar($empresa, [
            'tubete' => '3"',
            'tubete_produto_id' => $sku->id,
            'tubete_produto_codigo' => $sku->codigo,
            'tubete_rotulo' => 'TUBETE 3" 100MM C/LOGO',
        ]);

        $this->assertSame('3"', $out['tubete']);
        $this->assertNull($out['tubete_produto_id']);
        $this->assertNull($out['tubete_produto_codigo']);
        $this->assertNull($out['tubete_rotulo']);
    }

    private function grupo(string $codigo, string $nome, string $familia): ProdutoGrupo
    {
        return ProdutoGrupo::query()->create([
            'codigo' => $codigo,
            'nome' => $nome,
            'familia' => $familia,
            'natureza' => 'COMPRA',
            'tipo_item_sped' => '01',
            'situacao' => 'ATIVO',
        ]);
    }

    private function produto(Empresa $empresa, string $codigo, string $familia, int $grupoId, string $descricao): Produto
    {
        return Produto::query()->create([
            'empresa_id' => $empresa->id,
            'codigo' => $codigo,
            'familia' => $familia,
            'grupo_id' => $grupoId,
            'descricao_fiscal' => $descricao,
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'situacao' => 'ATIVO',
        ]);
    }

    private function saldo(Empresa $empresa, Produto $produto, string $qtde): void
    {
        EstoqueSaldo::query()->create([
            'empresa_id' => $empresa->id,
            'produto_id' => $produto->id,
            'qtde' => $qtde,
            'unidade' => 'M2',
            'custo_medio' => '1',
        ]);
    }
}
