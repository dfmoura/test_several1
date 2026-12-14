<?php

namespace Tests\Unit;

use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Dfe\DfeDistribuicaoClient;
use App\Services\Dfe\DfeDistribuicaoResultado;
use App\Services\Dfe\DfeDocZip;
use App\Services\Entrada\EntradaXmlCompletoService;
use App\Services\Entrada\EntradaXmlService;
use App\Services\Fiscal\Sefaz\NfeManifestacaoDestinatarioService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class EntradaXmlCompletoTest extends TestCase
{
    use RefreshDatabase;

    public function test_ciencia_da_operacao_fake_registra_evento(): void
    {
        Config::set('literp.nfe.driver', 'fake');
        $empresa = $this->empresa();
        $chave = '31261259106901000105550050000000011003442027';

        $out = app(NfeManifestacaoDestinatarioService::class)->cienciaDaOperacao($empresa, $chave);

        $this->assertTrue($out['ok']);
        $this->assertSame('135', $out['c_stat']);
        $this->assertFalse($out['ja_registrado']);
    }

    public function test_buscar_xml_com_ciencia_quando_fisco_so_tem_resumo(): void
    {
        Config::set('literp.stage', 'homolog');
        Config::set('literp.dfe.driver', 'fake');
        Config::set('literp.nfe.driver', 'fake');
        Storage::fake('local');

        $empresa = $this->empresa();
        $chave = '31261259106901000105550050000000011003442027';
        $resumo = '<?xml version="1.0"?><resNFe xmlns="http://www.portalfiscal.inf.br/nfe">'
            .'<chNFe>'.$chave.'</chNFe><CNPJ>59106901000105</CNPJ>'
            .'<xNome>REDE ED+ MARTINS LTDA</xNome><vNF>267.28</vNF></resNFe>';

        Storage::disk('local')->put('entradas/NFE-IN-TEST.xml', $resumo);
        $doc = DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-TEST',
            'tipo' => 'NFE',
            'chave' => $chave,
            'status' => 'NA_CAIXA',
            'origem' => 'DFE',
            'schema_dfe' => 'resNFe_v1.01.xsd',
            'numero' => '1',
            'serie' => '5',
            'emitente_cnpj' => '59106901000105',
            'emitente_nome' => 'REDE ED+ MARTINS LTDA',
            'destinatario_cnpj' => $empresa->cnpj,
            'valor_total' => '267.28',
            'xml_path' => 'entradas/NFE-IN-TEST.xml',
            'preview' => [
                'resumo' => true,
                'itens' => [],
                'chave' => $chave,
                'estoque' => ['auto' => false, 'mensagem' => 'Resumo'],
            ],
            'warnings' => ['RESUMO_AN'],
        ]);

        $client = new class($chave, $empresa->cnpj) implements DfeDistribuicaoClient {
            public int $calls = 0;

            public function __construct(
                private string $chave,
                private string $dest,
            ) {}

            public function distNsu(string $cnpj, string $cUfAutor, string $ultNsu, string $pfxPath, string $senhaPfx, int $tpAmb): DfeDistribuicaoResultado
            {
                return new DfeDistribuicaoResultado('137', 'vazio', '0', '0', []);
            }

            public function consChNFe(string $cnpj, string $cUfAutor, string $chave, string $pfxPath, string $senhaPfx, int $tpAmb): DfeDistribuicaoResultado
            {
                $this->calls++;
                if ($this->calls === 1) {
                    $xml = '<resNFe xmlns="http://www.portalfiscal.inf.br/nfe"><chNFe>'.$this->chave.'</chNFe></resNFe>';

                    return new DfeDistribuicaoResultado('138', 'Documento localizado', '1', '1', [
                        new DfeDocZip('1', 'resNFe_v1.01.xsd', $xml),
                    ]);
                }

                $dest = str_pad(preg_replace('/\D/', '', $this->dest) ?: '0', 14, '0', STR_PAD_LEFT);
                $xml = '<?xml version="1.0"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
                    .'<NFe><infNFe Id="NFe'.$this->chave.'" versao="4.00">'
                    .'<ide><serie>5</serie><nNF>1</nNF><dhEmi>2026-12-11T18:28:18-03:00</dhEmi><tpNF>1</tpNF></ide>'
                    .'<emit><CNPJ>59106901000105</CNPJ><xNome>REDE ED+ MARTINS LTDA</xNome></emit>'
                    .'<dest><CNPJ>'.$dest.'</CNPJ></dest>'
                    .'<det nItem="1"><prod><cProd>A1</cProd><xProd>Item teste</xProd><NCM>39201099</NCM>'
                    .'<CFOP>5102</CFOP><uCom>UN</uCom><qCom>1.0000</qCom><vUnCom>267.2800</vUnCom>'
                    .'<vProd>267.28</vProd></prod></det>'
                    .'<total><ICMSTot><vProd>267.28</vProd><vNF>267.28</vNF></ICMSTot></total>'
                    .'</infNFe></NFe></nfeProc>';

                return new DfeDistribuicaoResultado('138', 'Documento localizado', '1', '1', [
                    new DfeDocZip('1', 'procNFe_v4.00.xsd', $xml),
                ]);
            }
        };
        $this->app->instance(DfeDistribuicaoClient::class, $client);

        $out = app(EntradaXmlCompletoService::class)->completar($doc, $empresa, User::factory()->create());

        $this->assertStringContainsString('Ciência registrada', $out['mensagem']);
        $this->assertFalse((bool) ($out['preview']['resumo'] ?? true));
        $this->assertNotEmpty($out['preview']['itens'] ?? []);
        $fresh = $doc->fresh();
        $this->assertSame('210210', $fresh->preview['manifestacao']['tipo'] ?? null);
        $this->assertTrue((bool) ($fresh->preview['manifestacao']['ok'] ?? false));
    }

    public function test_upload_xml_completo_substitui_resumo_mesma_chave(): void
    {
        Storage::fake('local');
        $empresa = $this->empresa();
        $user = User::factory()->create();
        $chave = '31261259106901000105550050000000011003442027';

        Storage::disk('local')->put('entradas/NFE-IN-UP.xml', '<resNFe><chNFe>'.$chave.'</chNFe></resNFe>');
        DocumentoEntrada::query()->create([
            'codigo' => 'NFE-IN-UP',
            'tipo' => 'NFE',
            'chave' => $chave,
            'status' => 'NA_CAIXA',
            'origem' => 'DFE',
            'xml_path' => 'entradas/NFE-IN-UP.xml',
            'preview' => ['resumo' => true, 'itens' => [], 'chave' => $chave],
            'warnings' => ['RESUMO_AN'],
            'destinatario_cnpj' => $empresa->cnpj,
        ]);

        $dest = preg_replace('/\D/', '', (string) $empresa->cnpj);
        $xml = '<?xml version="1.0"?><nfeProc xmlns="http://www.portalfiscal.inf.br/nfe" versao="4.00">'
            .'<NFe><infNFe Id="NFe'.$chave.'" versao="4.00">'
            .'<ide><serie>5</serie><nNF>1</nNF><dhEmi>2026-12-11T18:28:18-03:00</dhEmi><tpNF>1</tpNF></ide>'
            .'<emit><CNPJ>59106901000105</CNPJ><xNome>REDE ED+ MARTINS LTDA</xNome></emit>'
            .'<dest><CNPJ>'.$dest.'</CNPJ></dest>'
            .'<det nItem="1"><prod><cProd>A1</cProd><xProd>Item upload</xProd><NCM>39201099</NCM>'
            .'<CFOP>5102</CFOP><uCom>UN</uCom><qCom>1.0000</qCom><vUnCom>267.2800</vUnCom>'
            .'<vProd>267.28</vProd></prod></det>'
            .'<total><ICMSTot><vProd>267.28</vProd><vNF>267.28</vNF></ICMSTot></total>'
            .'</infNFe></NFe></nfeProc>';

        $file = UploadedFile::fake()->createWithContent('nota.xml', $xml);
        $out = app(EntradaXmlService::class)->uploadNfe($file, $user, $empresa);

        $this->assertFalse($out['criado']);
        $this->assertFalse((bool) ($out['preview']['resumo'] ?? true));
        $this->assertSame('Item upload', $out['preview']['itens'][0]['x_prod'] ?? $out['preview']['itens'][0]['descricao'] ?? null);
        $this->assertSame(1, DocumentoEntrada::query()->where('chave', $chave)->count());
    }

    private function empresa(): Empresa
    {
        return Empresa::query()->create([
            'codigo' => 'EMP-TEST',
            'cnpj' => '67944764000106',
            'razao_social' => 'EMPRESA TESTE LITERP',
            'nome_fantasia' => 'TESTE',
            'crt' => 1,
            'ie' => '123',
            'uf' => 'MG',
            'municipio' => 'UBERLANDIA',
            'municipio_ibge' => '3170206',
            'cep' => '38400440',
            'logradouro' => 'Rua',
            'numero' => '1',
            'bairro' => 'Centro',
            'ativa' => true,
        ]);
    }
}
