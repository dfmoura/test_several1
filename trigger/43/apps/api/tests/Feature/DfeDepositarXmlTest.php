<?php

namespace Tests\Feature;

use App\Models\DfeDocumento;
use App\Models\DfeSyncEstado;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Compras\DfeImportXmlLocalService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class DfeDepositarXmlTest extends TestCase
{
    use RefreshDatabase;

    public function test_deposita_xml_na_caixa_sem_lancar_estoque(): void
    {
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));

        $xml = file_get_contents(base_path('tests/fixtures/nfe_entrada_colacril_udi.xml'));
        $this->assertNotFalse($xml);

        $compra = app(\App\Services\Fiscal\NfeCompraExtractor::class)->extractCompra($xml);
        $dest = preg_replace('/\D/', '', (string) ($compra['dest_cnpj'] ?? ''));

        [$user, $empresa] = $this->userCompras($dest);

        Sanctum::actingAs($user);

        $res = $this
            ->withHeaders([
                'X-Empresa-Id' => (string) $empresa->id,
                'Accept' => 'application/json',
            ])
            ->post('/api/v1/dfe-documentos/depositar-xml', [
                'file' => UploadedFile::fake()->createWithContent('nfe.xml', $xml),
            ]);

        $res->assertCreated();
        $res->assertJsonPath('data.criados', 1);
        $res->assertJsonPath('data.atualizados', 0);
        $res->assertJsonPath('data.erros', []);
        $res->assertJsonPath('data.documentos.0.chave', $compra['chave_nfe']);
        $res->assertJsonPath('data.documentos.0.situacao', DfeDocumento::SITUACAO_DISPONIVEL);
        $res->assertJsonPath('data.documentos.0.tem_xml', true);

        $doc = DfeDocumento::query()->where('empresa_id', $empresa->id)->first();
        $this->assertNotNull($doc);
        $this->assertTrue($doc->temXml());
        $this->assertSame(DfeImportXmlLocalService::ORIGEM_MANUAL, $doc->resumo['origem'] ?? null);
        $this->assertNull($doc->ordem_compra_id);

        $estado = DfeSyncEstado::query()->where('empresa_id', $empresa->id)->first();
        $this->assertNotNull($estado);
        $this->assertStringContainsString('Depósito manual', (string) $estado->sync_mensagem);
        $this->assertFalse((bool) $estado->primeira_hidratacao_completa);

        $this->assertDatabaseCount('estoque_movimentos', 0);
        $this->assertDatabaseCount('titulos', 0);
        $this->assertDatabaseCount('nfe_entradas', 0);
    }

    public function test_recusa_destinatario_diferente_e_exige_permissao(): void
    {
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));

        $xml = file_get_contents(base_path('tests/fixtures/nfe_entrada_colacril_udi.xml'));
        $this->assertNotFalse($xml);

        [$user, $empresa] = $this->userCompras('11222333000181');
        Sanctum::actingAs($user);

        $this
            ->withHeaders([
                'X-Empresa-Id' => (string) $empresa->id,
                'Accept' => 'application/json',
            ])
            ->post('/api/v1/dfe-documentos/depositar-xml', [
                'file' => UploadedFile::fake()->createWithContent('nfe.xml', $xml),
            ])
            ->assertStatus(422);

        $this->assertSame(0, DfeDocumento::query()->where('empresa_id', $empresa->id)->count());

        $user->revokePermissionTo('compras.escrever');
        $user->givePermissionTo('compras.ler');

        $this
            ->withHeaders([
                'X-Empresa-Id' => (string) $empresa->id,
                'Accept' => 'application/json',
            ])
            ->post('/api/v1/dfe-documentos/depositar-xml', [
                'file' => UploadedFile::fake()->createWithContent('nfe.xml', $xml),
            ])
            ->assertForbidden();
    }

    public function test_deposito_idempotente_por_chave(): void
    {
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));

        $xml = file_get_contents(base_path('tests/fixtures/nfe_entrada_colacril_udi.xml'));
        $this->assertNotFalse($xml);

        $compra = app(\App\Services\Fiscal\NfeCompraExtractor::class)->extractCompra($xml);
        $dest = preg_replace('/\D/', '', (string) ($compra['dest_cnpj'] ?? ''));
        [$user, $empresa] = $this->userCompras($dest);
        Sanctum::actingAs($user);

        $payload = [
            'file' => UploadedFile::fake()->createWithContent('nfe.xml', $xml),
        ];

        $headers = [
            'X-Empresa-Id' => (string) $empresa->id,
            'Accept' => 'application/json',
        ];

        $this
            ->withHeaders($headers)
            ->post('/api/v1/dfe-documentos/depositar-xml', $payload)
            ->assertCreated()
            ->assertJsonPath('data.criados', 1);

        $this
            ->withHeaders($headers)
            ->post('/api/v1/dfe-documentos/depositar-xml', [
                'file' => UploadedFile::fake()->createWithContent('nfe-again.xml', $xml),
            ])
            ->assertCreated()
            ->assertJsonPath('data.criados', 0)
            ->assertJsonPath('data.atualizados', 1);

        $this->assertSame(1, DfeDocumento::query()->where('empresa_id', $empresa->id)->count());
    }

    /**
     * @return array{0: User, 1: Empresa}
     */
    private function userCompras(string $cnpj): array
    {
        Permission::findOrCreate('compras.ler', 'web');
        Permission::findOrCreate('compras.escrever', 'web');

        $empresa = Empresa::query()->create([
            'codigo' => 'EMP-DEP'.substr(md5($cnpj), 0, 4),
            'razao_social' => 'Depósito XML',
            'nome_fantasia' => 'DEP',
            'cnpj' => $cnpj,
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'estoque_ativo' => true,
        ]);

        $user = User::query()->create([
            'codigo' => 'USR-DEP'.substr(md5($cnpj), 0, 4),
            'name' => 'Compras Depósito',
            'email' => 'dep-'.substr(md5($cnpj), 0, 8).'@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $empresa->id,
        ]);
        $user->givePermissionTo(['compras.ler', 'compras.escrever']);
        $user->empresas()->attach([$empresa->id]);

        return [$user, $empresa];
    }
}
