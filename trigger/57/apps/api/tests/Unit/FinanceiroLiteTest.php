<?php

namespace Tests\Unit;

use App\Models\FinanceiroConciliacao;
use App\Models\FinanceiroConta;
use App\Models\FinanceiroMovimento;
use App\Models\FinanceiroNatureza;
use App\Models\Titulo;
use App\Models\User;
use App\Services\Financeiro\FinanceiroService;
use App\Services\Financeiro\TituloBaixaService;
use App\Services\Financeiro\NfseAdnService;
use App\Services\Financeiro\NfseDanfseService;
use App\Services\Integracao\IntegracaoCredencialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Tests\TestCase;

class FinanceiroLiteTest extends TestCase
{
    use RefreshDatabase;

    public function test_avulso_nao_altera_titulos_existentes_e_ofx_nao_duplica(): void
    {
        $svc = app(FinanceiroService::class);
        $natureza = FinanceiroNatureza::query()->where('codigo', 'DESP-OPER')->firstOrFail();

        $antes = Titulo::query()->count();
        $t = $svc->criarAvulso([
            'tipo' => 'PAGAR',
            'natureza_id' => $natureza->id,
            'valor' => '150.00',
            'vencimento' => '2026-12-20',
            'descricao' => 'Aluguel',
        ]);

        $this->assertSame('PAGAR', $t->tipo);
        $this->assertSame('AVULSO', $t->origem);
        $this->assertNull($t->faturamento_id);
        $this->assertSame($antes + 1, Titulo::query()->count());

        $conta = $svc->criarConta(['nome' => 'Banco teste', 'origem' => 'OFX']);
        $ofx = <<<'OFX'
<OFX><BANKTRANLIST>
<STMTTRN><DTPOSTED>20261210120000<TRNAMT>-150.00<FITID>ABC123<MEMO>Aluguel</STMTTRN>
<STMTTRN><DTPOSTED>20261211120000<TRNAMT>80.50<FITID>ABC124<MEMO>Pix recebido</STMTTRN>
</BANKTRANLIST></OFX>
OFX;
        $um = $svc->importarOfx($conta, $ofx);
        $dois = $svc->importarOfx($conta, $ofx);
        $this->assertSame(2, $um['importados']);
        $this->assertSame(0, $dois['importados']);
        $this->assertSame(2, $dois['repetidos']);

        $lista = $svc->movimentos($conta->id, null);
        $this->assertCount(2, $lista);
        $this->assertArrayHasKey('vinculos', $lista[0]);
        $this->assertSame($conta->id, $lista[0]['conta_id']);
    }

    public function test_nfse_upload_e_lancamento_gera_pagar_sem_estoque(): void
    {
        $user = User::factory()->create();
        $svc = app(FinanceiroService::class);
        $xml = <<<'XML'
<?xml version="1.0"?>
<NFSe>
  <infNFSe Id="NFS12345678901234567890123456789012345678901234567890">
    <nNFSe>88</nNFSe>
    <dhEmi>2026-12-09T10:00:00</dhEmi>
    <emit><CNPJ>11222333000181</CNPJ><xNome>Prestador Teste</xNome></emit>
    <vServ>320.00</vServ>
  </infNFSe>
</NFSe>
XML;
        $file = UploadedFile::fake()->createWithContent('nota.xml', $xml);
        $nota = $svc->nfseUpload($file, $user);
        $this->assertSame('CAIXA', $nota->status);
        $this->assertSame('320.00', (string) $nota->valor_total);

        $natureza = FinanceiroNatureza::query()->where('codigo', 'DESP-SERV')->firstOrFail();
        $nota = $svc->nfseLancar($nota, ['natureza_id' => $natureza->id, 'vencimento' => '2026-12-30']);
        $this->assertSame('VINCULADA', $nota->status);
        $tit = Titulo::query()->where('nfse_tomada_id', $nota->id)->first();
        $this->assertNotNull($tit);
        $this->assertSame('PAGAR', $tit->tipo);
        $this->assertSame('NFSE_TOMADA', $tit->origem);
        $this->assertSame('ABERTO', $tit->status);

        $danfse = app(NfseDanfseService::class);
        $this->assertStringContainsString('<nNFSe>88</nNFSe>', $danfse->xml($nota));
        $html = $danfse->html($nota);
        $this->assertStringContainsString('DANFSe', $html);
        $this->assertStringContainsString('Documento Auxiliar da NFS-e', $html);
        $this->assertStringContainsString('EMITENTE DA NFS-e', $html);
        $this->assertStringContainsString('88', $html);
        $this->assertStringContainsString('Prestador Teste', $html);
    }

    public function test_lote_adn_le_xml_gzip_da_nfse(): void
    {
        $xml = '<NFSe><infNFSe Id="NFS12345678901234567890123456789012345678901234567890"><nNFSe>9</nNFSe></infNFSe></NFSe>';
        $lote = app(NfseAdnService::class)->interpretar([
            'StatusProcessamento' => 'DOCUMENTOS_LOCALIZADOS',
            'LoteDFe' => [[
                'NSU' => 4,
                'TipoDocumento' => 'NFSE',
                'ArquivoXml' => base64_encode(gzencode($xml) ?: ''),
            ]],
        ], '0');

        $this->assertCount(1, $lote['documentos']);
        $this->assertSame('4', $lote['max_nsu']);
        $this->assertStringContainsString('<nNFSe>9</nNFSe>', $lote['documentos'][0]['xml']);
    }

    public function test_inter_ja_cadastrado_aparece_como_conta_pronta(): void
    {
        config([
            'literp.cobranca.client_id' => '',
            'literp.cobranca.client_secret' => '',
        ]);
        $user = User::factory()->create();
        app(IntegracaoCredencialService::class)->salvarCobranca([
            'driver' => 'sandbox',
            'implantado' => true,
            'client_id' => 'cid-empresa-financeiro',
            'client_secret' => 'segredo-empresa',
            'conta_corrente' => '12345678',
            'cert_pem' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----",
            'key_pem' => "-----BEGIN PRIVATE KEY-----\nMIIB\n-----END PRIVATE KEY-----",
        ], $user);

        $svc = app(FinanceiroService::class);
        $primeira = $svc->contas();
        $segunda = $svc->contas();

        $this->assertCount(1, $primeira);
        $this->assertSame('INTER', $primeira[0]['origem']);
        $this->assertSame('Inter', $primeira[0]['banco']);
        $this->assertCount(1, $segunda);
        $this->assertSame(1, FinanceiroConta::query()->where('origem', 'INTER')->count());

        $inter = $svc->interDaEmpresa();
        $this->assertTrue($inter['configurado']);
        $this->assertSame('sandbox', $inter['driver']);
        $this->assertTrue($inter['implantado']);
        $this->assertNotEmpty($inter['client_id_hint']);
        $this->assertStringNotContainsString('cid-empresa-financeiro', (string) $inter['client_id_hint']);
    }

    public function test_desfazer_vinculo_reabre_titulo_baixado_na_conciliacao(): void
    {
        $user = User::factory()->create();
        $svc = app(FinanceiroService::class);
        $natureza = FinanceiroNatureza::query()->where('codigo', 'DESP-OPER')->firstOrFail();
        $titulo = $svc->criarAvulso([
            'tipo' => 'PAGAR',
            'natureza_id' => $natureza->id,
            'valor' => '150.00',
            'vencimento' => '2026-12-10',
            'descricao' => 'Aluguel',
        ]);
        $conta = $svc->criarConta(['nome' => 'Banco teste', 'origem' => 'OFX']);
        $svc->importarOfx($conta, <<<'OFX'
<OFX><BANKTRANLIST>
<STMTTRN><DTPOSTED>20261210120000<TRNAMT>-150.00<FITID>REV123<MEMO>Aluguel</STMTTRN>
</BANKTRANLIST></OFX>
OFX);
        $mov = FinanceiroMovimento::query()->where('fitid', 'REV123')->firstOrFail();
        $svc->conciliar($mov, [$titulo->id], $user);
        $this->assertSame('BAIXADO', $titulo->fresh()->status);
        $this->assertSame('CONCILIADO', $mov->fresh()->status);
        $this->assertSame((int) $natureza->id, (int) $mov->fresh()->natureza_id);

        $svc->desfazerMovimento($mov->fresh());
        $this->assertSame('PENDENTE', $mov->fresh()->status);
        $this->assertNull($mov->fresh()->natureza_id);
        $this->assertSame('ABERTO', $titulo->fresh()->status);
        $this->assertSame(0, FinanceiroConciliacao::query()->where('movimento_id', $mov->id)->count());

        app(TituloBaixaService::class)->baixar($titulo->fresh(), $user);
        $titulo->fresh()->forceFill(['baixado_em' => now()->subDay()])->save();
        $svc->conciliar($mov->fresh(), [$titulo->id], $user);
        $svc->desfazerMovimento($mov->fresh());
        $this->assertSame('BAIXADO', $titulo->fresh()->status);
        $this->assertSame('PENDENTE', $mov->fresh()->status);
    }

    public function test_conciliar_com_natureza_explicita_nao_herda_do_titulo(): void
    {
        $user = User::factory()->create();
        $svc = app(FinanceiroService::class);
        $doTitulo = FinanceiroNatureza::query()->where('codigo', 'DESP-SERV')->firstOrFail();
        $escolhida = FinanceiroNatureza::query()->where('codigo', 'DESP-MERC')->firstOrFail();
        $this->assertNotSame((int) $doTitulo->id, (int) $escolhida->id);

        $titulo = $svc->criarAvulso([
            'tipo' => 'PAGAR',
            'natureza_id' => $doTitulo->id,
            'valor' => '4110.33',
            'vencimento' => '2026-12-15',
            'descricao' => 'Mercadoria Pix',
        ]);
        $conta = $svc->criarConta(['nome' => 'Nubank teste', 'origem' => 'OFX']);
        $svc->importarOfx($conta, <<<'OFX'
<OFX><BANKTRANLIST>
<STMTTRN><DTPOSTED>20261215120000<TRNAMT>-4110.33<FITID>TIPO456<MEMO>Pix mercadoria</STMTTRN>
</BANKTRANLIST></OFX>
OFX);
        $mov = FinanceiroMovimento::query()->where('fitid', 'TIPO456')->firstOrFail();

        $svc->conciliar($mov, [$titulo->id], $user, (int) $escolhida->id);
        $this->assertSame((int) $escolhida->id, (int) $mov->fresh()->natureza_id);
        $this->assertSame((int) $doTitulo->id, (int) $titulo->fresh()->natureza_id);
    }

    public function test_resultado_agrupa_pelo_tipo_do_extrato_e_classificacao_avulsa(): void
    {
        $user = User::factory()->create();
        $svc = app(FinanceiroService::class);
        $servico = FinanceiroNatureza::query()->where('codigo', 'DESP-SERV')->firstOrFail();
        $mercadoria = FinanceiroNatureza::query()->where('codigo', 'DESP-MERC')->firstOrFail();
        $receita = FinanceiroNatureza::query()->where('codigo', 'REC-VENDA')->firstOrFail();

        $titulo = $svc->criarAvulso([
            'tipo' => 'PAGAR',
            'natureza_id' => $servico->id,
            'valor' => '100.00',
            'vencimento' => '2026-12-10',
            'descricao' => 'NFSe tomada',
        ]);
        $conta = $svc->criarConta(['nome' => 'Banco resultado', 'origem' => 'OFX']);
        $svc->importarOfx($conta, <<<'OFX'
<OFX><BANKTRANLIST>
<STMTTRN><DTPOSTED>20261210120000<TRNAMT>-100.00<FITID>RES1<MEMO>Pix compra</STMTTRN>
<STMTTRN><DTPOSTED>20261211120000<TRNAMT>50.00<FITID>RES2<MEMO>Pix recebido avulso</STMTTRN>
</BANKTRANLIST></OFX>
OFX);
        $movCompra = FinanceiroMovimento::query()->where('fitid', 'RES1')->firstOrFail();
        $movAvulso = FinanceiroMovimento::query()->where('fitid', 'RES2')->firstOrFail();
        $svc->conciliar($movCompra, [$titulo->id], $user, (int) $mercadoria->id);
        $svc->conciliar($movAvulso, [], $user, (int) $receita->id);

        $res = $svc->resultado('2026-12-01', '2026-12-31');
        $porNome = collect($res['por_natureza'])->keyBy('natureza');

        $this->assertSame('100.00', $porNome['Compra de mercadoria']['valor']);
        $this->assertSame('DESPESA', $porNome['Compra de mercadoria']['grupo']);
        $this->assertFalse($porNome->has('Serviço tomado'));
        $this->assertSame('50.00', $porNome['Receita de venda']['valor']);
        $this->assertSame('50.00', $res['receitas']);
        $this->assertSame('100.00', $res['despesas']);
        $this->assertSame('-50.00', $res['resultado']);
    }

    public function test_natureza_cadastro_renomeia_desativa_e_protege_sistema(): void
    {
        $svc = app(FinanceiroService::class);
        $nova = $svc->criarNatureza('Aluguel da loja', 'DESPESA');
        $this->assertFalse((bool) $nova->sistema);
        $this->assertTrue((bool) $nova->ativo);

        try {
            $svc->criarNatureza('aluguel da loja', 'DESPESA');
            $this->fail('Duplicata no mesmo grupo deveria falhar.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('nome', $e->errors());
        }

        $svc->atualizarNatureza($nova, ['nome' => 'Aluguel comercial']);
        $this->assertSame('Aluguel comercial', $nova->fresh()->nome);

        $svc->atualizarNatureza($nova->fresh(), ['ativo' => false]);
        $this->assertFalse((bool) $nova->fresh()->ativo);

        $sistema = FinanceiroNatureza::query()->where('codigo', 'DESP-MERC')->firstOrFail();
        try {
            $svc->atualizarNatureza($sistema, ['ativo' => false]);
            $this->fail('Natureza de sistema não pode desativar.');
        } catch (\Illuminate\Validation\ValidationException $e) {
            $this->assertArrayHasKey('ativo', $e->errors());
        }
        $this->assertTrue((bool) $sistema->fresh()->ativo);
    }
}
