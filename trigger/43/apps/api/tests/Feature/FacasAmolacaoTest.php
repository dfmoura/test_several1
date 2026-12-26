<?php

namespace Tests\Feature;

use App\Models\DfeDocumento;
use App\Models\Empresa;
use App\Models\NfseTomada;
use App\Models\OrcFacaAmolacao;
use App\Models\OrcMapaFaca;
use App\Models\OperacaoFiscal;
use App\Models\Parceiro;
use App\Models\PerfilFiscal;
use App\Models\User;
use App\Services\Fiscal\PerfilFiscalSeedService;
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
        $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/danfe")
            ->assertStatus(422);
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
<?xml version="1.0"?><nfeProc><NFe><infNFe><ide><natOp>Retorno de Mercadoria ou Bem Recebido para Conserto/Reparo</natOp></ide><det><prod><xProd>FACA PARA AMOLACAO</xProd><NCM>82089000</NCM><CFOP>6916</CFOP></prod><imposto><ICMS><ICMSSN102><CSOSN>400</CSOSN></ICMSSN102></ICMS></imposto></det><total><ICMSTot><vNF>100.00</vNF></ICMSTot></total><infAdic><infCpl>RETORNO DE REMESSA RECEBIDO ATRAVES DA NOTA(S) FISCAL(IS) 006.435 EMISSAO(OES) 05/08/2026.</infCpl></infAdic></infNFe></NFe></nfeProc>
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
            ->assertJsonPath('data.retorno.cfop', '6916')
            ->assertJsonPath('data.retorno.ncm', '82089000')
            ->assertJsonPath('data.retorno.remessa_nf_numero', '006.435')
            ->assertJsonPath('data.remessa_nf_numero', '006.435')
            ->assertJsonPath('data.remessa_emitida_em', '2026-08-05');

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

    public function test_remessa_nao_emite_sem_perfil_e_nao_vira_venda(): void
    {
        Sanctum::actingAs($this->comercial);
        $hdr = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->empresa->update(['uf' => 'MG', 'crt' => 3, 'regime' => 'LUCRO_REAL']);
        $faca = $this->criarFaca($this->empresa, '12X12');

        $envio = $this->withHeaders($hdr)->postJson('/api/v1/facas/amolacoes', [
            'mapa_faca_ids' => [$faca->id],
            'prestador' => 'PERFIL INDUSTRIA DE FACAS',
        ]);
        $envio->assertCreated();
        $id = (int) $envio->json('data.id');

        $preview = $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/preview")
            ->assertOk();
        $this->assertFalse((bool) $preview->json('data.apto'));
        $this->assertNotEmpty($preview->json('data.pendencias'));

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/emitir-remessa", [
                'ncm' => '82089000',
                'valor' => '100.00',
            ])
            ->assertStatus(422);

        $this->assertDatabaseMissing('faturamentos', ['empresa_id' => $this->empresa->id]);
        $this->assertDatabaseMissing('documento_fiscal_saidas', ['empresa_id' => $this->empresa->id]);
    }

    public function test_ncm_sugerido_so_do_retorno_do_mesmo_prestador(): void
    {
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));
        Sanctum::actingAs($this->comercial);
        $hdr = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->empresa->update(['uf' => 'MG', 'crt' => 3, 'regime' => 'LUCRO_REAL']);
        $faca = $this->criarFaca($this->empresa, '13X13');

        $envio = $this->withHeaders($hdr)->postJson('/api/v1/facas/amolacoes', [
            'mapa_faca_ids' => [$faca->id],
            'prestador' => 'PERFIL INDUSTRIA DE FACAS ROTATIVAS LTDA',
        ]);
        $envio->assertCreated();
        $id = (int) $envio->json('data.id');

        $xmlOutro = <<<'XML'
<?xml version="1.0"?><nfeProc><NFe><infNFe><det><prod><xProd>FACA PARA AMOLACAO</xProd><NCM>84439199</NCM><CFOP>6916</CFOP></prod></det></infNFe></NFe></nfeProc>
XML;
        $xmlPrestador = <<<'XML'
<?xml version="1.0"?><nfeProc><NFe><infNFe><det><prod><xProd>FACA PARA AMOLACAO</xProd><NCM>82089000</NCM><CFOP>6916</CFOP></prod></det></infNFe></NFe></nfeProc>
XML;
        $disk = Storage::disk((string) config('erp.dfe.xml_disk', 'local'));
        $disk->put('dfe-documentos/'.$this->empresa->id.'/mlc.xml', $xmlOutro);
        $disk->put('dfe-documentos/'.$this->empresa->id.'/perfil.xml', $xmlPrestador);

        DfeDocumento::query()->create([
            'empresa_id' => $this->empresa->id,
            'nsu' => '89',
            'chave' => str_repeat('7', 44),
            'numero' => '43401',
            'emit_nome' => 'PERFIL INDUSTRIA DE FACAS ROTATIVAS - LTDA',
            'emit_cnpj' => '55760417000144',
            'data_emissao' => '2026-09-20',
            'valor_total' => '100.00',
            'situacao' => DfeDocumento::SITUACAO_DISPONIVEL,
            'xml_path' => 'dfe-documentos/'.$this->empresa->id.'/perfil.xml',
        ]);
        DfeDocumento::query()->create([
            'empresa_id' => $this->empresa->id,
            'nsu' => '90',
            'chave' => str_repeat('8', 44),
            'numero' => '174910',
            'emit_nome' => 'MLC INDUSTRIA MECANICA LTDA',
            'emit_cnpj' => '00000000000191',
            'data_emissao' => '2026-12-02',
            'valor_total' => '70.00',
            'situacao' => DfeDocumento::SITUACAO_DISPONIVEL,
            'xml_path' => 'dfe-documentos/'.$this->empresa->id.'/mlc.xml',
        ]);

        $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/preview")
            ->assertOk()
            ->assertJsonPath('data.ncm', '82089000');
    }

    public function test_ciclo_remessa_xml_cancelamento_e_reemissao_sem_fat(): void
    {
        Storage::fake('local');
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));
        config(['erp.nfe.driver' => 'fake', 'erp.fiscal_emissor' => 'sefaz']);

        Sanctum::actingAs($this->comercial);
        $hdr = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->prepararEmitenteRemessa();
        $parceiro = $this->criarPrestador();
        $this->gravarPerfilRemessaCrt3();

        $faca = $this->criarFaca($this->empresa, '14X14');
        $envio = $this->withHeaders($hdr)->postJson('/api/v1/facas/amolacoes', [
            'mapa_faca_ids' => [$faca->id],
            'prestador' => $parceiro->razao_social,
            'parceiro_id' => $parceiro->id,
        ]);
        $envio->assertCreated();
        $id = (int) $envio->json('data.id');

        $preview = $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/preview?ncm=82089000")
            ->assertOk();
        $this->assertTrue((bool) $preview->json('data.apto'), implode(' ', $preview->json('data.pendencias') ?? []));
        $this->assertSame('6915', $preview->json('data.cfop'));

        $ultimoAntes = (int) (\Illuminate\Support\Facades\DB::table('nfe_series_controle')
            ->where('empresa_id', $this->empresa->id)
            ->value('ultimo_numero') ?? 0);
        $previaDanfe = $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/previa-danfe?ncm=82089000&valor=100.00")
            ->assertOk();
        $this->assertTrue((bool) $previaDanfe->json('data.previa'));
        $this->assertNull($previaDanfe->json('data.documento.chave'));
        $this->assertSame('6915', $previaDanfe->json('data.documento.previa.itens.0.cfop'));
        $this->assertSame('82089000', $previaDanfe->json('data.documento.previa.itens.0.ncm'));
        $this->assertFalse((bool) $previaDanfe->json('data.documento.previa.oficial'));
        $ultimoDepois = (int) (\Illuminate\Support\Facades\DB::table('nfe_series_controle')
            ->where('empresa_id', $this->empresa->id)
            ->value('ultimo_numero') ?? 0);
        $this->assertSame($ultimoAntes, $ultimoDepois);

        $emitida = $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/emitir-remessa", [
                'ncm' => '82089000',
                'valor' => '100.00',
            ])
            ->assertOk();
        $chave = (string) $emitida->json('data.remessa_chave');
        $this->assertSame(44, strlen($chave));
        $this->assertSame('AUTORIZADO', $emitida->json('data.remessa_status'));
        $this->assertNotEmpty($emitida->json('data.remessa_autorizada_em'));

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/emitir-remessa", [
                'ncm' => '82089000',
                'valor' => '100.00',
            ])
            ->assertStatus(422);

        $this->withHeaders($hdr)
            ->get("/api/v1/facas/amolacoes/{$id}/remessa/xml")
            ->assertOk()
            ->assertHeader('content-type', 'application/xml; charset=utf-8');

        $danfe = $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/danfe")
            ->assertOk();
        $this->assertSame($chave, $danfe->json('data.documento.chave'));
        $this->assertSame('NFE', $danfe->json('data.documento.tipo'));
        $this->assertSame('6915', $danfe->json('data.documento.previa.itens.0.cfop'));
        $this->assertSame('82089000', $danfe->json('data.documento.previa.itens.0.ncm'));
        $this->assertNotEmpty($danfe->json('data.documento.previa.emitente.cnpj'));
        $this->assertTrue((bool) $danfe->json('data.xml_disponivel'));
        $this->assertSame($emitida->json('data.codigo'), $danfe->json('data.codigo'));

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/cancelar")
            ->assertStatus(422);

        $cancelada = $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/cancelar-remessa", [
                'justificativa' => 'Cancelamento de ensaio da remessa de conserto',
            ])
            ->assertOk();
        $this->assertSame('CANCELADO', $cancelada->json('data.remessa_status'));
        $this->assertSame($chave, $cancelada->json('data.remessa_chave'));

        $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/danfe")
            ->assertOk()
            ->assertJsonPath('data.documento.status', 'CANCELADO')
            ->assertJsonPath('data.documento.previa.cancelada', true)
            ->assertJsonPath('data.documento.chave', $chave);

        $reemitida = $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/emitir-remessa", [
                'ncm' => '82089000',
                'valor' => '100.00',
            ])
            ->assertOk();
        $this->assertSame('AUTORIZADO', $reemitida->json('data.remessa_status'));
        $this->assertNotSame($chave, $reemitida->json('data.remessa_chave'));

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/cancelar-remessa", [
                'justificativa' => 'Cancelamento para encerrar o envio de ensaio',
            ])
            ->assertOk();

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/cancelar")
            ->assertOk()
            ->assertJsonPath('data.situacao', 'CANCELADA');

        $this->assertDatabaseMissing('faturamentos', ['empresa_id' => $this->empresa->id]);
        $this->assertDatabaseMissing('documento_fiscal_saidas', ['empresa_id' => $this->empresa->id]);
        $this->assertDatabaseMissing('titulos', ['empresa_id' => $this->empresa->id]);
    }

    public function test_danfe_da_remessa_permanece_depois_do_retorno(): void
    {
        Storage::fake('local');
        Storage::fake((string) config('erp.dfe.xml_disk', 'local'));
        config(['erp.nfe.driver' => 'fake', 'erp.fiscal_emissor' => 'sefaz']);

        Sanctum::actingAs($this->comercial);
        $hdr = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->prepararEmitenteRemessa();
        $parceiro = $this->criarPrestador();
        $this->gravarPerfilRemessaCrt3();

        $faca = $this->criarFaca($this->empresa, '15X15');
        $envio = $this->withHeaders($hdr)->postJson('/api/v1/facas/amolacoes', [
            'mapa_faca_ids' => [$faca->id],
            'prestador' => $parceiro->razao_social,
            'parceiro_id' => $parceiro->id,
        ]);
        $envio->assertCreated();
        $id = (int) $envio->json('data.id');

        $emitida = $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/emitir-remessa", [
                'ncm' => '82089000',
                'valor' => '100.00',
            ])
            ->assertOk();
        $chave = (string) $emitida->json('data.remessa_chave');

        $this->withHeaders($hdr)
            ->postJson("/api/v1/facas/amolacoes/{$id}/retornar")
            ->assertOk()
            ->assertJsonPath('data.situacao', 'RETORNADA');

        $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/danfe")
            ->assertOk()
            ->assertJsonPath('data.documento.chave', $chave)
            ->assertJsonPath('data.documento.previa.itens.0.cfop', '6915');

        $this->withHeaders($hdr)
            ->get("/api/v1/facas/amolacoes/{$id}/remessa/xml")
            ->assertOk();
    }

    public function test_simples_nao_emite_remessa_com_csosn_de_venda(): void
    {
        Sanctum::actingAs($this->comercial);
        $hdr = ['X-Empresa-Id' => (string) $this->empresa->id];
        $this->prepararEmitenteRemessa();
        $this->empresa->update([
            'crt' => 1,
            'regime' => 'SIMPLES_NACIONAL',
        ]);
        $parceiro = $this->criarPrestador();
        app(PerfilFiscalSeedService::class)->ensureCanonicos($this->empresa->fresh());
        $faca = $this->criarFaca($this->empresa, '15X15');
        $envio = $this->withHeaders($hdr)->postJson('/api/v1/facas/amolacoes', [
            'mapa_faca_ids' => [$faca->id],
            'prestador' => $parceiro->razao_social,
            'parceiro_id' => $parceiro->id,
        ]);
        $envio->assertCreated();
        $id = (int) $envio->json('data.id');

        $preview = $this->withHeaders($hdr)
            ->getJson("/api/v1/facas/amolacoes/{$id}/remessa/preview?ncm=82089000")
            ->assertOk();
        $this->assertFalse((bool) $preview->json('data.apto'));
        $pendencias = implode(' ', $preview->json('data.pendencias') ?? []);
        $this->assertStringContainsString('Perfil fiscal da remessa', $pendencias);
    }

    private function prepararEmitenteRemessa(): void
    {
        $this->empresa->update([
            'cnpj' => '01423183000110',
            'ie' => '7023251210034',
            'ie_status' => 'OK',
            'regime' => 'LUCRO_REAL',
            'crt' => 3,
            'cnae' => '1813099',
            'logradouro' => 'AVENIDA MARCOS DE FREITAS COSTA',
            'numero' => '385',
            'bairro' => 'Daniel Fonseca',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'cep' => '38400328',
            'ibge' => '3170206',
            'venda_ativa' => true,
        ]);
    }

    private function criarPrestador(): Parceiro
    {
        return Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-AMO-PF',
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => '55760417000144',
            'razao_social' => 'PERFIL INDUSTRIA DE FACAS ROTATIVAS LTDA',
            'papel_fornecedor' => true,
            'situacao' => 'ATIVO',
            'regime' => 'SIMPLES_NACIONAL',
            'ind_ie_dest' => 9,
            'emite_documento_fiscal' => true,
            'logradouro' => 'Rua das Facas',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Sao Paulo',
            'uf' => 'SP',
            'cep' => '01001000',
            'ibge' => '3550308',
        ]);
    }

    private function gravarPerfilRemessaCrt3(): void
    {
        app(PerfilFiscalSeedService::class)->ensureCanonicos($this->empresa->fresh());
        $op = OperacaoFiscal::query()
            ->where('empresa_id', $this->empresa->id)
            ->where('finalidade', OperacaoFiscal::FINALIDADE_REMESSA_CONSERTO)
            ->firstOrFail();
        PerfilFiscal::query()->create([
            'empresa_id' => $this->empresa->id,
            'operacao_fiscal_id' => $op->id,
            'vigencia_inicio' => now()->toDateString(),
            'vigencia_fim' => null,
            'ativo' => true,
            'aplica_crt' => [3],
            'csosn' => null,
            'cst_icms' => '41',
            'p_icms' => '0.0000',
            'mod_bc' => 3,
            'cst_pis' => '08',
            'p_pis' => '0.0000',
            'cst_cofins' => '08',
            'p_cofins' => '0.0000',
            'cst_ipi' => '53',
            'c_enq' => '999',
            'p_ipi' => '0.0000',
            'base_legal_icms' => 'Art. 7 RICMS/MG — remessa para conserto (ensaio)',
            'grupo_tributario' => null,
            'ncm' => null,
        ]);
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
