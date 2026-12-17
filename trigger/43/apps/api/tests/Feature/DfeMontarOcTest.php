<?php

namespace Tests\Feature;

use App\Models\DfeDocumento;
use App\Models\Empresa;
use App\Models\OrdemCompra;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\ProdutoFornecedorCodigo;
use App\Models\User;
use App\Services\Compras\DfeImportXmlLocalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DfeMontarOcTest extends TestCase
{
    use RefreshDatabase;

    public function test_preview_e_commit_cria_rascunho_sem_lancar_estoque(): void
    {
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));

        $xml = file_get_contents(base_path('tests/fixtures/nfe_entrada_colacril_udi.xml'));
        $this->assertNotFalse($xml);

        $compra = app(\App\Services\Fiscal\NfeCompraExtractor::class)->extractCompra($xml);
        $dest = preg_replace('/\D/', '', (string) ($compra['dest_cnpj'] ?? ''));
        $emit = preg_replace('/\D/', '', (string) ($compra['emit']['cnpj_cpf'] ?? ''));
        $cProd = (string) ($compra['itens'][0]['c_prod'] ?? '');

        [$user, $empresa] = $this->userCompras($dest);
        $fornecedor = $this->criarFornecedor($empresa, $emit, (string) ($compra['emit']['razao_social'] ?? 'Forn'));
        $produto = $this->criarProduto($empresa);
        ProdutoFornecedorCodigo::query()->create([
            'empresa_id' => $empresa->id,
            'fornecedor_id' => $fornecedor->id,
            'produto_id' => $produto->id,
            'c_prod' => $cProd,
            'x_prod' => $compra['itens'][0]['x_prod'] ?? null,
        ]);

        app(DfeImportXmlLocalService::class)->importarXml(
            $empresa,
            $xml,
            $dest,
            true,
            'colacril.xml',
            DfeImportXmlLocalService::ORIGEM_MANUAL,
        );

        $doc = DfeDocumento::query()->where('empresa_id', $empresa->id)->first();
        $this->assertNotNull($doc);
        $this->assertTrue($doc->temXml());

        Sanctum::actingAs($user);
        $h = [
            'X-Empresa-Id' => (string) $empresa->id,
            'Accept' => 'application/json',
        ];

        $preview = $this->withHeaders($h)
            ->postJson("/api/v1/dfe-documentos/{$doc->id}/montar-oc/preview")
            ->assertOk()
            ->json('data');

        $this->assertTrue($preview['pode_criar']);
        $this->assertSame([], $preview['bloqueios']);
        $this->assertGreaterThanOrEqual(1, $preview['resumo']['linhas_ok']);
        $this->assertSame($produto->id, $preview['itens'][0]['produto_id']);

        $commit = $this->withHeaders($h)
            ->postJson("/api/v1/dfe-documentos/{$doc->id}/montar-oc")
            ->assertCreated()
            ->json('data');

        $this->assertSame(OrdemCompra::STATUS_ABERTA, $commit['ordem_compra']['status']);
        $this->assertSame(OrdemCompra::ORIGEM_XML, $commit['ordem_compra']['origem']);
        $this->assertSame($fornecedor->id, $commit['ordem_compra']['fornecedor_id']);
        $this->assertNotEmpty($commit['ordem_compra']['itens']);
        $this->assertSame('AMARRADA', $commit['documento']['situacao']);
        $this->assertSame((int) $commit['ordem_compra']['id'], (int) $commit['documento']['ordem_compra']['id']);

        $doc->refresh();
        $this->assertSame((int) $commit['ordem_compra']['id'], (int) $doc->ordem_compra_id);
        $this->assertSame(DfeDocumento::SITUACAO_AMARRADA, $doc->situacao);

        $this->assertDatabaseCount('estoque_movimentos', 0);
        $this->assertDatabaseCount('titulos', 0);
        $this->assertDatabaseCount('nfe_entradas', 0);
    }

    public function test_preview_bloqueia_sem_fornecedor_ou_sku(): void
    {
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));

        $xml = file_get_contents(base_path('tests/fixtures/nfe_entrada_colacril_udi.xml'));
        $this->assertNotFalse($xml);
        $compra = app(\App\Services\Fiscal\NfeCompraExtractor::class)->extractCompra($xml);
        $dest = preg_replace('/\D/', '', (string) ($compra['dest_cnpj'] ?? ''));

        [$user, $empresa] = $this->userCompras($dest);
        app(DfeImportXmlLocalService::class)->importarXml(
            $empresa,
            $xml,
            $dest,
            true,
            'colacril.xml',
            DfeImportXmlLocalService::ORIGEM_MANUAL,
        );
        $doc = DfeDocumento::query()->where('empresa_id', $empresa->id)->firstOrFail();

        Sanctum::actingAs($user);
        $h = [
            'X-Empresa-Id' => (string) $empresa->id,
            'Accept' => 'application/json',
        ];

        $preview = $this->withHeaders($h)
            ->postJson("/api/v1/dfe-documentos/{$doc->id}/montar-oc/preview")
            ->assertOk()
            ->json('data');

        $this->assertFalse($preview['pode_criar']);
        $this->assertNotEmpty($preview['bloqueios']);

        $this->withHeaders($h)
            ->postJson("/api/v1/dfe-documentos/{$doc->id}/montar-oc")
            ->assertStatus(422);
    }

    /**
     * @return array{0: User, 1: Empresa}
     */
    private function userCompras(string $cnpj): array
    {
        Permission::findOrCreate('compras.ler', 'web');
        Permission::findOrCreate('compras.escrever', 'web');

        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-MOC'.substr(md5($cnpj), 0, 4),
            'razao_social' => 'Montar OC',
            'nome_fantasia' => 'MOC',
            'cnpj' => $cnpj,
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $user = User::query()->create([
            'codigo' => 'USR-MOC'.substr(md5($cnpj), 0, 4),
            'name' => 'Compras Montar',
            'email' => 'moc-'.substr(md5($cnpj), 0, 8).'@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $empresa->id,
        ]);
        $user->givePermissionTo(['compras.ler', 'compras.escrever']);
        $user->empresas()->attach([$empresa->id]);

        return [$user, $empresa];
    }

    private function criarFornecedor(Empresa $empresa, string $cnpj, string $razao): Parceiro
    {
        return Parceiro::query()->create([
            'empresa_id' => $empresa->id,
            'codigo' => 'PAR-MOC1',
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => $cnpj,
            'razao_social' => $razao,
            'papel_fornecedor' => true,
            'situacao' => 'ATIVO',
            'cadastro_fiscal_completo' => true,
        ]);
    }

    private function criarProduto(Empresa $empresa): Produto
    {
        return Produto::query()->create([
            'empresa_id' => $empresa->id,
            'codigo' => 'MP-MOC-1',
            'familia' => 'MP',
            'grupo' => 'MP-GER',
            'descricao_fiscal' => 'Insumo montar OC',
            'ncm' => '39199010',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'custo_medio' => '0',
            'situacao' => 'ATIVO',
        ]);
    }
}
