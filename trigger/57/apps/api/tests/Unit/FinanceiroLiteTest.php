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

        $svc->desfazerMovimento($mov->fresh());
        $this->assertSame('PENDENTE', $mov->fresh()->status);
        $this->assertSame('ABERTO', $titulo->fresh()->status);
        $this->assertSame(0, FinanceiroConciliacao::query()->where('movimento_id', $mov->id)->count());

        app(TituloBaixaService::class)->baixar($titulo->fresh(), $user);
        $titulo->fresh()->forceFill(['baixado_em' => now()->subDay()])->save();
        $svc->conciliar($mov->fresh(), [$titulo->id], $user);
        $svc->desfazerMovimento($mov->fresh());
        $this->assertSame('BAIXADO', $titulo->fresh()->status);
        $this->assertSame('PENDENTE', $mov->fresh()->status);
    }
}
