<?php

namespace Tests\Feature;

use App\Models\DocumentoFiscalSaida;
use App\Models\Empresa;
use App\Models\EmpresaContaFinanceira;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\NaturezaGerencial;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Cadastros\NaturezaGerencialService;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Fiscal\FiscalSaidaDefaults;
use App\Services\Fiscal\FocusPayloadBuilder;
use App\Services\Fiscal\Sefaz\NfeXmlBuilder;
use App\Services\Fiscal\XmlFiscalAcervo;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

class NfeMistaEAcervoXmlTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private User $user;

    private Parceiro $parceiro;

    protected function setUp(): void
    {
        parent::setUp();

        config([
            'erp.fiscal_emissor' => 'sefaz',
            'erp.nfe.driver' => 'fake',
            'erp.stage' => 'homolog',
        ]);
        Storage::fake('local');

        foreach (['faturamento.ler', 'faturamento.escrever', 'financeiro.ler'] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        app(NaturezaGerencialService::class)->seedCatalog();
        $this->assertNotNull(NaturezaGerencial::query()->where('codigo', '1.01.01')->first());

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-MIXNF',
            'razao_social' => 'RLP ETIQUETAS AUTO ADESIVOS LTDA',
            'nome_fantasia' => 'RLP',
            'cnpj' => '01423183000110',
            'ie' => '7023251210034',
            'ie_status' => 'OK',
            'regime' => 'SIMPLES_NACIONAL',
            'crt' => 1,
            'cnae' => '1813099',
            'logradouro' => 'AVENIDA MARCOS DE FREITAS COSTA',
            'numero' => '385',
            'bairro' => 'Daniel Fonseca',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'cep' => '38400328',
            'ibge' => '3170206',
            'situacao' => 'ATIVA',
            'venda_ativa' => true,
            'im_obrigatoria_nfse' => false,
        ]);

        EmpresaContaFinanceira::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'CFIN-MIX01',
            'tipo' => EmpresaContaFinanceira::TIPO_BANCO,
            'descricao' => 'Conta PIX',
            'banco_codigo' => '077',
            'principal' => true,
            'ativa' => true,
            'ordem' => 0,
        ]);

        $this->parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-MIXNF',
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => '00000000000191',
            'razao_social' => 'CLIENTE NF',
            'papel_cliente' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
            'emite_documento_fiscal' => true,
            'finalidade' => 'USO_CONSUMO',
            'consumidor_final' => true,
            'ind_ie_dest' => 9,
            'email_xml' => 'xml@cliente.test',
            'logradouro' => 'Rua Cliente',
            'numero' => '10',
            'bairro' => 'Centro',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'cep' => '38400000',
            'ibge' => '3170206',
            'limite_credito' => '10000.00',
            'condicao_pagamento' => '28 DDL',
            'forma_pagamento' => 'PIX',
        ]);

        $this->user = User::query()->create([
            'codigo' => 'USR-MIXNF',
            'name' => 'Fiscal misto',
            'email' => 'fiscal.misto@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->user->givePermissionTo(['faturamento.ler', 'faturamento.escrever', 'financeiro.ler']);
        $this->user->empresas()->attach($this->empresa->id, ['padrao' => true]);
        Sanctum::actingAs($this->user);
    }

    /** @return array<string, string> */
    private function h(): array
    {
        return ['X-Empresa-Id' => (string) $this->empresa->id];
    }

    public function test_xml_misto_tem_natop_do_conjunto_e_cfop_por_item(): void
    {
        $pa = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PA-MIX-01',
            'familia' => 'PA',
            'grupo' => 'PA-ETQ',
            'descricao_fiscal' => 'ETIQUETA',
            'unidade_comercial' => 'UN',
            'ncm' => '39191090',
            'situacao' => 'ATIVO',
        ]);
        $rev = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'REV-MIX-01',
            'familia' => 'REV',
            'descricao_fiscal' => 'RIBBON',
            'unidade_comercial' => 'UN',
            'ncm' => '96121000',
            'situacao' => 'ATIVO',
        ]);

        $pedido = $this->criarPedidoPa();
        $fat = Faturamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'FAT-MIX-01',
            'pedido_id' => $pedido->id,
            'orcamento_id' => $pedido->orcamento_id,
            'parceiro_id' => $this->parceiro->id,
            'status' => Faturamento::STATUS_CONFIRMADO,
            'nf_status' => Faturamento::NF_PENDENTE,
            'valor_bruto' => '150.00',
            'valor_adiantamento' => '0.00',
            'valor_a_cobrar' => '150.00',
            'condicao_pagamento' => 'À vista',
            'forma_pagamento' => 'PIX',
            'faturado_em' => now(),
        ]);

        $built = app(NfeXmlBuilder::class)->montar(
            $this->empresa,
            $this->parceiro,
            $fat,
            [
                [
                    'familia_fiscal' => 'REV',
                    'descricao' => 'RIBBON',
                    'unidade' => 'UN',
                    'qtde' => '1',
                    'valor' => '50.00',
                    'preco_unitario' => '50.00',
                    'produto' => $rev,
                ],
                [
                    'familia_fiscal' => 'PA-ETQ',
                    'descricao' => 'ETIQUETA',
                    'unidade' => 'UN',
                    'qtde' => '1',
                    'valor' => '100.00',
                    'preco_unitario' => '100.00',
                    'produto' => $pa,
                ],
            ],
            ['serie' => 1, 'numero' => 91],
            2,
        );

        $xml = $built['xml'];
        $this->assertStringContainsString('<natOp>'.FiscalSaidaDefaults::NATUREZA_MISTA.'</natOp>', $xml);
        $this->assertStringContainsString('<CFOP>5102</CFOP>', $xml);
        $this->assertStringContainsString('<CFOP>5101</CFOP>', $xml);
        $this->assertSame(1, substr_count($xml, '<natOp>'));

        $previa = app(FocusPayloadBuilder::class)->nfe(
            $this->empresa,
            $this->parceiro,
            $fat,
            [
                [
                    'familia_fiscal' => 'REV',
                    'descricao' => 'RIBBON',
                    'unidade' => 'UN',
                    'qtde' => '1',
                    'valor' => '50.00',
                    'preco_unitario' => '50.00',
                    'produto' => $rev,
                ],
                [
                    'familia_fiscal' => 'PA-ETQ',
                    'descricao' => 'ETIQUETA',
                    'unidade' => 'UN',
                    'qtde' => '1',
                    'valor' => '100.00',
                    'preco_unitario' => '100.00',
                    'produto' => $pa,
                ],
            ],
            'FAT-MIX-01',
        );
        $this->assertSame(FiscalSaidaDefaults::NATUREZA_MISTA, $previa['payload']['natureza_operacao']);
        $cfops = array_column($previa['payload']['items'], 'cfop');
        $this->assertContains('5102', $cfops);
        $this->assertContains('5101', $cfops);
    }

    public function test_mei_emite_cfop_5102_na_venda_de_pa(): void
    {
        $this->empresa->regime = 'MEI';
        $this->empresa->crt = 4;
        $this->empresa->save();

        $ped = $this->criarPedidoPa();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('AUTORIZADA', $ok->json('data.nf_status'));
        $fatId = (int) $ok->json('data.id');
        $docId = (int) $ok->json('data.documentos_fiscais.0.id');
        $xml = $this->withHeaders($this->h())
            ->get("/api/v1/faturamentos/{$fatId}/documentos/{$docId}/xml");
        $xml->assertOk();
        $corpo = $xml->streamedContent();
        $this->assertStringContainsString('<CRT>4</CRT>', $corpo);
        $this->assertStringContainsString('<CFOP>5102</CFOP>', $corpo);
        $this->assertStringNotContainsString('<CFOP>5101</CFOP>', $corpo);
    }

    public function test_autorizacao_grava_acervo_e_download_permanece(): void
    {
        $ped = $this->criarPedidoPa();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $chave = (string) $ok->json('data.documentos_fiscais.0.chave');
        $fatId = (int) $ok->json('data.id');
        $docId = (int) $ok->json('data.documentos_fiscais.0.id');

        $path = app(XmlFiscalAcervo::class)->pathNfeSaida($this->empresa->id, $chave);
        Storage::disk('local')->assertExists($path);

        $xml = $this->withHeaders($this->h())
            ->get("/api/v1/faturamentos/{$fatId}/documentos/{$docId}/xml");
        $xml->assertOk();
        $this->assertStringContainsString('nfeProc', $xml->streamedContent());
        $this->assertStringContainsString('<CFOP>5101</CFOP>', $xml->streamedContent());
        $this->assertStringContainsString(
            '<natOp>'.FiscalSaidaDefaults::NATUREZA_PA.'</natOp>',
            $xml->streamedContent(),
        );
    }

    public function test_cancelamento_grava_evento_no_acervo(): void
    {
        $ped = $this->criarPedidoPa();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $fatId = (int) $ok->json('data.id');
        $chave = (string) $ok->json('data.documentos_fiscais.0.chave');

        $canc = $this->withHeaders($this->h())->postJson("/api/v1/faturamentos/{$fatId}/cancelar-nf", [
            'justificativa' => 'Cancelamento de teste homologacao SEFAZ fake.',
        ]);
        $canc->assertOk();

        $path = app(XmlFiscalAcervo::class)->pathEventoSaida(
            $this->empresa->id,
            $chave,
            '110111',
            1,
        );
        Storage::disk('local')->assertExists($path);
        $this->assertSame(
            DocumentoFiscalSaida::STATUS_CANCELADO,
            $canc->json('data.documentos_fiscais.0.status'),
        );
    }

    public function test_download_reidrata_acervo_a_partir_do_json(): void
    {
        $ped = $this->criarPedidoPa();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $chave = (string) $ok->json('data.documentos_fiscais.0.chave');
        $fatId = (int) $ok->json('data.id');
        $docId = (int) $ok->json('data.documentos_fiscais.0.id');
        $path = app(XmlFiscalAcervo::class)->pathNfeSaida($this->empresa->id, $chave);
        Storage::disk('local')->delete($path);
        Storage::disk('local')->assertMissing($path);

        $this->withHeaders($this->h())
            ->get("/api/v1/faturamentos/{$fatId}/documentos/{$docId}/xml")
            ->assertOk();
        Storage::disk('local')->assertExists($path);
    }

    private function criarPedidoPa(): Pedido
    {
        $orc = Orcamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => 901,
            'codigo' => 'ORC-2026-MIX1',
            'versao' => 1,
            'parceiro_id' => $this->parceiro->id,
            'cliente_nome' => 'CLIENTE NF',
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => AdiantamentoService::FIN_LIBERADO,
            'input_snapshot' => [
                'condicao_pagamento' => '28 DDL',
                'forma_pagamento' => 'PIX',
            ],
            'result_snapshot' => ['faixas' => [[
                'quantidade' => 10000,
                'valor_etiqueta' => '3500.00',
                'valor_matriz' => '0',
                'valor_total' => '3500.00',
            ]]],
            'prazo_entrega_dias' => 10,
            'validade_dias' => 7,
            'tolerancia_qtd_pct' => 20,
        ]);

        $pedido = Pedido::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PED-2026-MIX1',
            'orcamento_id' => $orc->id,
            'parceiro_id' => $this->parceiro->id,
            'status' => Pedido::STATUS_PRODUZIDO,
            'faixa_index' => 0,
            'tolerancia_qtd_pct' => '20',
            'prazo_entrega_dias' => 10,
            'snapshot' => [
                'input' => [
                    'condicao_pagamento' => '28 DDL',
                    'forma_pagamento' => 'PIX',
                    'modo_entrega' => 'RETIRAR',
                ],
                'faixa' => [
                    'quantidade' => 10000,
                    'valor_etiqueta' => '3500.00',
                    'valor_total' => '3500.00',
                ],
            ],
        ]);

        $pa = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PA-MIX-FAT',
            'familia' => 'PA',
            'grupo' => 'PA-ETQ',
            'descricao_fiscal' => '',
            'unidade_comercial' => 'MIL',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1000',
            'ncm' => '39191090',
            'situacao' => 'ATIVO',
        ]);
        EstoqueSaldo::query()->create([
            'empresa_id' => $this->empresa->id,
            'produto_id' => $pa->id,
            'qtde' => '10000.0000',
            'unidade' => 'MIL',
            'custo_medio' => '0.120000',
        ]);

        PedidoItem::query()->create([
            'empresa_id' => $this->empresa->id,
            'pedido_id' => $pedido->id,
            'ordem' => 1,
            'necessidade' => PedidoItem::NEC_PRODUCAO,
            'familia_fiscal' => 'PA-ETQ',
            'produto_pa_id' => $pa->id,
            'descricao' => '100X50 · Couchê · 4 cor(es) · Verniz · Q 10000',
            'qtde_pedida' => '10000.0000',
            'qtde_produzida' => '10000.0000',
            'qtde_faturavel' => '10000.0000',
            'unidade' => 'MIL',
            'preco_unitario' => '0.350000',
            'valor_total' => '3500.00',
            'status' => PedidoItem::STATUS_PRODUZIDO,
            'especificacao' => [
                'medida' => '100X50',
                'papel' => 'Couchê',
                'cores' => 4,
                'acabamento' => 'Verniz',
            ],
        ]);

        return $pedido->fresh(['itens.produtoPa', 'parceiro', 'orcamento']) ?? $pedido;
    }
}
