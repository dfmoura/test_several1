<?php

namespace Tests\Feature;

use App\Models\DfeDocumento;
use App\Models\Empresa;
use App\Models\NfseTomada;
use App\Models\OrcFacaAmolacao;
use App\Models\OrcMapaFaca;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class FacasAmolacaoTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Empresa $outra;

    private User $comercial;

    private User $consulta;

    protected function setUp(): void
    {
        parent::setUp();

        Permission::findOrCreate('orcamento.ler', 'web');
        Permission::findOrCreate('orcamento.escrever', 'web');
        Permission::findOrCreate('compras.escrever', 'web');

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-AMO1',
            'razao_social' => 'Empresa Amolacao',
            'nome_fantasia' => 'Amola',
            'cnpj' => '00000000000434',
            'situacao' => 'ATIVA',
        ]);
        $this->outra = Empresa::query()->create([
            'codigo' => 'EMP-AMO2',
            'razao_social' => 'Outra Amolacao',
            'nome_fantasia' => 'Outra',
            'cnpj' => '00000000000515',
            'situacao' => 'ATIVA',
        ]);

        $this->comercial = User::query()->create([
            'codigo' => 'USR-AMO1',
            'name' => 'Comercial Amola',
            'email' => 'amola@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->comercial->empresas()->attach([$this->empresa->id, $this->outra->id]);
        $this->comercial->givePermissionTo(['orcamento.ler', 'orcamento.escrever', 'compras.escrever']);

        $this->consulta = User::query()->create([
            'codigo' => 'USR-AMO2',
            'name' => 'Consulta Amola',
            'email' => 'consulta-amola@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->consulta->empresas()->attach($this->empresa->id);
        $this->consulta->givePermissionTo('orcamento.ler');
    }

    public function test_envio_retorno_e_bloqueio_de_inativar(): void
    {
        Sanctum::actingAs($this->comercial);
        $hdr = ['X-Empresa-Id' => (string) $this->empresa->id];
        $faca = $this->criarFaca($this->empresa, '10X10');

        $envio = $this->withHeaders($hdr)->postJson('/api/v1/facas/amolacoes', [
            'mapa_faca_ids' => [$faca->id],
            'prestador' => 'PERFIL FACAS',
            'os_prestador' => '18980',
        ]);
        $envio->assertCreated();
        $this->assertSame('ENVIADA', $envio->json('data.situacao'));
        $this->assertStringStartsWith('AMO-', (string) $envio->json('data.codigo'));

        $lista = $this->withHeaders($hdr)->getJson('/api/v1/facas?q=10X10');
        $lista->assertOk();
        $this->assertTrue($lista->json('items.0.em_amolacao'));

        $resumo = $this->withHeaders($hdr)->getJson('/api/v1/facas/resumo');
        $resumo->assertOk();
        $this->assertSame(1, $resumo->json('data.em_amolacao'));

        $inativar = $this->withHeaders($hdr)->patchJson("/api/v1/facas/{$faca->id}/ativo", ['ativo' => false]);
        $inativar->assertStatus(422);

        $id = (int) $envio->json('data.id');
        $retorno = $this->withHeaders($hdr)->postJson("/api/v1/facas/amolacoes/{$id}/retornar");
        $retorno->assertOk();
        $this->assertSame('RETORNADA', $retorno->json('data.situacao'));

        $depois = $this->withHeaders($hdr)->getJson('/api/v1/facas?q=10X10');
        $this->assertFalse($depois->json('items.0.em_amolacao'));
    }

    public function test_consulta_nao_envia_e_outra_emp_nao_ve(): void
    {
        Sanctum::actingAs($this->consulta);
        $faca = $this->criarFaca($this->empresa, '11X11');
        $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/facas/amolacoes', [
                'mapa_faca_ids' => [$faca->id],
                'prestador' => 'PERFIL FACAS',
            ])
            ->assertForbidden();

        Sanctum::actingAs($this->comercial);
        $envio = $this->withHeader('X-Empresa-Id', (string) $this->empresa->id)
            ->postJson('/api/v1/facas/amolacoes', [
                'mapa_faca_ids' => [$faca->id],
                'prestador' => 'PERFIL FACAS',
            ]);
        $envio->assertCreated();
        $id = (int) $envio->json('data.id');

        $this->withHeader('X-Empresa-Id', (string) $this->outra->id)
            ->getJson("/api/v1/facas/amolacoes/{$id}")
            ->assertNotFound();

        $listaB = $this->withHeader('X-Empresa-Id', (string) $this->outra->id)
            ->getJson('/api/v1/facas/amolacoes');
        $listaB->assertOk();
        $this->assertSame(0, $listaB->json('total'));
    }

    public function test_vincula_nfse_e_retorno_sem_estoque_e_recusa_oc(): void
    {
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));
        Sanctum::actingAs($this->comercial);
        $hdr = ['X-Empresa-Id' => (string) $this->empresa->id];
        $faca = $this->criarFaca($this->empresa, '12X12');

        $envio = $this->withHeaders($hdr)->postJson('/api/v1/facas/amolacoes', [
            'mapa_faca_ids' => [$faca->id],
            'prestador' => 'PERFIL INDUSTRIA DE FACAS',
        ]);
        $envio->assertCreated();
        $id = (int) $envio->json('data.id');

        $nfse = NfseTomada::query()->create([
            'empresa_id' => $this->empresa->id,
            'nsu' => '10',
            'tipo_documento' => 'NFSE',
            'numero' => '222',
            'data_emissao' => '2026-09-20',
            'emit_cnpj' => '55760417000144',
            'emit_nome' => 'PERFIL INDUSTRIA DE FACAS',
            'valor_total' => '400.00',
            'situacao' => NfseTomada::SITUACAO_CAIXA,
        ]);

        $xml = <<<'XML'
<?xml version="1.0"?><nfeProc><NFe><infNFe><ide><natOp>Retorno de Mercadoria ou Bem Recebido para Conserto/Reparo</natOp></ide><det><prod><xProd>FACA PARA AMOLACAO</xProd><NCM>82089000</NCM><CFOP>6916</CFOP></prod></det></infNFe></NFe></nfeProc>
XML;
        $path = 'dfe-documentos/'.$this->empresa->id.'/retorno.xml';
        Storage::disk((string) config('erp.dfe.xml_disk', 'local'))->put($path, $xml);

        $dfe = DfeDocumento::query()->create([
            'empresa_id' => $this->empresa->id,
            'nsu' => '20',
            'chave' => str_repeat('9', 44),
            'numero' => '43401',
            'emit_nome' => 'PERFIL INDUSTRIA DE FACAS',
            'emit_cnpj' => '55760417000144',
            'data_emissao' => '2026-09-20',
            'valor_total' => '100.00',
            'situacao' => DfeDocumento::SITUACAO_DISPONIVEL,
            'xml_path' => $path,
        ]);

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/vincular-nfse", ['nfse_tomada_id' => $nfse->id])
            ->assertOk()
            ->assertJsonPath('data.nfse.numero', '222');

        $this->assertSame(NfseTomada::SITUACAO_CAIXA, $nfse->fresh()->situacao);

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/vincular-retorno", ['dfe_documento_id' => $dfe->id])
            ->assertOk()
            ->assertJsonPath('data.retorno.cfop', '6916');

        $this->assertSame(DfeDocumento::SITUACAO_DISPONIVEL, $dfe->fresh()->situacao);
        $this->assertNull($dfe->fresh()->ordem_compra_id);

        $this->withHeaders($hdr)
            ->postJson("/api/v1/dfe-documentos/{$dfe->id}/montar-oc/preview")
            ->assertStatus(422);

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/retornar")
            ->assertOk();

        $this->assertSame(0, OrcFacaAmolacao::query()->where('situacao', 'ENVIADA')->count());
    }

    private function criarFaca(Empresa $empresa, string $medida): OrcMapaFaca
    {
        return OrcMapaFaca::query()->create([
            'empresa_id' => $empresa->id,
            'medida' => $medida,
            'formato' => 'RETA',
            'faca' => 'RETA',
            'maquina_catalogo' => 'BETA',
            'puxada' => 10,
            'z' => 10,
            'repeticao' => 1,
            'largura_faca' => 10,
            'completa' => true,
            'label' => $medida.' RETA',
            'ativo' => true,
        ]);
    }
}
