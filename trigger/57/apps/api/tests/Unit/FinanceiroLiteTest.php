<?php

namespace Tests\Unit;

use App\Models\FinanceiroNatureza;
use App\Models\Titulo;
use App\Models\User;
use App\Services\Financeiro\FinanceiroService;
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
    }
}
