<?php

namespace Tests\Feature;

use App\Models\DocumentoFiscalSaida;
use App\Models\EstoqueMovimento;
use App\Models\EstoqueSaldo;
use App\Models\Empresa;
use App\Models\EmpresaContaFinanceira;
use App\Models\Faturamento;
use App\Models\FiscalHub;
use App\Models\NaturezaGerencial;
use App\Models\Orcamento;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Cadastros\NaturezaGerencialService;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Fiscal\FiscalHubCrypto;
use App\Services\Fiscal\FocusPayloadBuilder;
use App\Services\Fiscal\Sefaz\NfeXmlBuilder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Tests\TestCase;

/**
 * BL-051 — NF-e/NFS-e no faturar, hub Focus, IM opcional, isolamento EMP.
 */
class EmissaoFiscalSaidaTest extends TestCase
{
    use RefreshDatabase;

    private Empresa $empresa;

    private Empresa $outraEmp;

    private User $comercial;

    private Parceiro $parceiro;

    protected function setUp(): void
    {
        parent::setUp();

        // phpunit.xml + isolamento do .env do Compose (stub/fake/local).
        config([
            'erp.fiscal_emissor' => 'sefaz',
            'erp.nfe.driver' => 'sefaz',
            'erp.stage' => 'testing',
        ]);

        foreach ([
            'faturamento.ler',
            'faturamento.escrever',
            'financeiro.ler',
            'fiscal.hubs.gerir',
        ] as $p) {
            Permission::findOrCreate($p, 'web');
        }

        app(NaturezaGerencialService::class)->seedCatalog();
        $this->assertNotNull(NaturezaGerencial::query()->where('codigo', '1.01.01')->first());

        $this->empresa = Empresa::query()->create([
            'codigo' => 'EMP-NFE1',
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
        $this->outraEmp = Empresa::query()->create([
            'codigo' => 'EMP-NFE2',
            'razao_social' => 'Outra EMP',
            'cnpj' => '00000000000272',
            'situacao' => 'ATIVA',
        ]);

        EmpresaContaFinanceira::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'CFIN-00001',
            'tipo' => EmpresaContaFinanceira::TIPO_BANCO,
            'descricao' => 'Conta PIX',
            'banco_codigo' => '077',
            'principal' => true,
            'ativa' => true,
            'ordem' => 0,
        ]);

        $this->parceiro = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-NFE01',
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

        $this->comercial = User::query()->create([
            'codigo' => 'USR-NFE1',
            'name' => 'Fiscal FAT',
            'email' => 'fiscal.nfe@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->empresa->id,
        ]);
        $this->comercial->givePermissionTo(['faturamento.ler', 'faturamento.escrever', 'financeiro.ler', 'fiscal.hubs.gerir']);
        $this->comercial->empresas()->attach($this->empresa->id, ['padrao' => true]);
        Sanctum::actingAs($this->comercial);
    }

    /**
     * @return array<string, string>
     */
    private function h(?Empresa $emp = null): array
    {
        return ['X-Empresa-Id' => (string) ($emp ?? $this->empresa)->id];
    }

    private int $seq = 1;

    /**
     * @param  array<string, mixed>  $overrides
     */
    private function criarPedidoProduzido(array $overrides = []): Pedido
    {
        $n = $this->seq++;
        $orc = Orcamento::query()->create([
            'empresa_id' => $this->empresa->id,
            'ano' => 2026,
            'numero' => $n + 800,
            'codigo' => 'ORC-2026-N'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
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
                'valor_matriz' => (string) ($overrides['valor_matriz'] ?? '0'),
                'valor_total' => (string) ($overrides['valor_total'] ?? '3500.00'),
            ]]],
            'prazo_entrega_dias' => 10,
            'validade_dias' => 7,
            'tolerancia_qtd_pct' => 20,
        ]);

        $pedido = Pedido::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PED-2026-N'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
            'orcamento_id' => $orc->id,
            'parceiro_id' => $this->parceiro->id,
            'status' => Pedido::STATUS_PRODUZIDO,
            'faixa_index' => 0,
            'tolerancia_qtd_pct' => '20',
            'prazo_entrega_dias' => 10,
            'snapshot' => [
                'input' => array_filter([
                    'condicao_pagamento' => '28 DDL',
                    'forma_pagamento' => 'PIX',
                    'modo_entrega' => $overrides['modo_entrega'] ?? 'RETIRAR',
                    'mod_frete' => $overrides['mod_frete'] ?? null,
                    'transportador_id' => $overrides['transportador_id'] ?? null,
                    'transportador_nome' => $overrides['transportador_nome'] ?? null,
                    'valor_desconto' => $overrides['desconto'] ?? null,
                ], static fn ($v) => $v !== null),
                'faixa' => [
                    'quantidade' => 10000,
                    'valor_etiqueta' => '3500.00',
                    'valor_matriz' => (string) ($overrides['valor_matriz'] ?? '0'),
                    'valor_total' => (string) ($overrides['valor_total'] ?? '3500.00'),
                ],
            ],
        ]);

        $familia = $overrides['familia_fiscal'] ?? 'PA-ETQ';
        $produtoPaId = array_key_exists('produto_pa_id', $overrides)
            ? $overrides['produto_pa_id']
            : null;
        $famUp = strtoupper(trim((string) $familia));
        if (
            $produtoPaId === null
            && ! array_key_exists('produto_pa_id', $overrides)
            && $famUp !== ''
            && ! str_starts_with($famUp, 'SVC')
        ) {
            $pa = Produto::query()->create([
                'empresa_id' => $this->empresa->id,
                'codigo' => 'PA-NFE-'.str_pad((string) $n, 4, '0', STR_PAD_LEFT),
                'familia' => str_starts_with($famUp, 'REV') ? 'REV' : 'PA',
                'grupo' => str_starts_with($famUp, 'REV') ? 'REV' : 'PA-ETQ',
                'descricao_fiscal' => '',
                'unidade_comercial' => 'MIL',
                'unidade_interna' => 'UN',
                'fator_conversao' => '1000',
                'ncm' => $overrides['ncm'] ?? '39191090',
                'situacao' => 'ATIVO',
            ]);
            EstoqueSaldo::query()->create([
                'empresa_id' => $this->empresa->id,
                'produto_id' => $pa->id,
                'qtde' => '10000.0000',
                'unidade' => 'MIL',
                'custo_medio' => '0.120000',
            ]);
            $produtoPaId = $pa->id;
        }

        PedidoItem::query()->create([
            'empresa_id' => $this->empresa->id,
            'pedido_id' => $pedido->id,
            'ordem' => 1,
            'necessidade' => $overrides['necessidade'] ?? PedidoItem::NEC_PRODUCAO,
            'familia_fiscal' => $familia,
            'produto_pa_id' => $produtoPaId,
            'descricao' => $overrides['descricao'] ?? '100X50 · Couchê · 4 cor(es) · Verniz · Q 10000',
            'qtde_pedida' => '10000.0000',
            'qtde_produzida' => '10000.0000',
            'qtde_faturavel' => '10000.0000',
            'unidade' => 'MIL',
            'preco_unitario' => '0.350000',
            'valor_total' => '3500.00',
            'status' => PedidoItem::STATUS_PRODUZIDO,
            'especificacao' => $overrides['especificacao'] ?? [
                'medida' => '100X50',
                'papel' => 'Couchê',
                'cores' => 4,
                'acabamento' => 'Verniz',
                'tubete' => '3"',
                'etiq_por_rolo' => 1000,
                'saida_etiqueta' => 'ESQUERDA',
                'modelos_composicao' => [
                    ['nome' => 'Padrão'],
                ],
            ],
        ]);

        return $pedido->fresh(['itens.produtoPa', 'parceiro', 'orcamento']) ?? $pedido;
    }

    private function habilitarSefazFake(): void
    {
        config([
            'erp.nfe.driver' => 'fake',
            'erp.stage' => 'homolog',
            'erp.fiscal_emissor' => 'sefaz',
        ]);
    }

    public function test_sem_hub_fatura_e_deixa_nfe_planejada(): void
    {
        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('PENDENTE', $ok->json('data.nf_status'));
        $this->assertSame('NFE', $ok->json('data.documentos_fiscais.0.tipo'));
        $this->assertSame('PLANEJADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertNull($ok->json('data.documentos_fiscais.0.chave'));
        $this->assertNull($ok->json('data.documentos_fiscais.0.numero'));
        $this->assertFalse($ok->json('data.documentos_fiscais.0.xml_disponivel'));
        $this->assertFalse($ok->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertNull($ok->json('data.documentos_fiscais.0.previa.chave'));
        $this->assertNull($ok->json('data.documentos_fiscais.0.previa.numero'));
        $this->assertSame('01423183000110', $ok->json('data.documentos_fiscais.0.envio_hub.cnpj_emitente'));
        $this->assertArrayNotHasKey('numero', $ok->json('data.documentos_fiscais.0.envio_hub'));
        $this->assertArrayNotHasKey('_meta', $ok->json('data.documentos_fiscais.0.envio_hub'));
        $this->assertNotEmpty($ok->json('data.documentos_fiscais.0.envio_hub.items'));
        $this->assertSame(1, Faturamento::query()->count());

        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertSame('01423183000110', $payload['cnpj_emitente'] ?? null);
        $this->assertArrayNotHasKey('numero', $payload);

        $fatId = $ok->json('data.id');
        $get = $this->withHeaders($this->h())->getJson("/api/v1/faturamentos/{$fatId}");
        $get->assertOk();
        $this->assertSame('PLANEJADO', $get->json('data.documentos_fiscais.0.status'));
        $this->assertFalse($get->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertSame('CLIENTE NF', $get->json('data.documentos_fiscais.0.previa.destinatario.nome'));
        $this->assertStringContainsString(
            'AVENIDA MARCOS DE FREITAS COSTA',
            (string) $get->json('data.documentos_fiscais.0.previa.emitente.endereco'),
        );
        $this->assertSame('55', $get->json('data.documentos_fiscais.0.previa.modelo'));
        $this->assertNull($get->json('data.documentos_fiscais.0.previa.numero'));
    }

    public function test_nfe_incorpora_matriz_no_pa_e_nao_lista_cliche(): void
    {
        $ped = $this->criarPedidoProduzido([
            'valor_matriz' => '340.00',
            'valor_total' => '3840.00',
            'especificacao' => [
                'medida' => '100X50',
                'papel' => 'Couchê',
                'cores' => 4,
                'acabamento' => 'Verniz',
                'tubete' => '3"',
                'etiq_por_rolo' => 1000,
                'saida_etiqueta' => 'ESQUERDA',
                'modelos_composicao' => [
                    ['nome' => 'Frente'],
                    ['nome' => 'Verso'],
                ],
            ],
        ]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('3840.00', $ok->json('data.valor_bruto'));
        $this->assertSame('340.00', $ok->json('data.snapshot.valor_matriz'));
        $descricoesFat = collect($ok->json('data.itens'))->pluck('descricao')->all();
        $this->assertContains('Matriz / clichê', $descricoesFat);

        $items = $ok->json('data.documentos_fiscais.0.envio_hub.items');
        // Frente + Verso → 2 det PA; matriz embutida no unitário (ADR_NFE_ITENS_POR_MODELO).
        $this->assertCount(2, $items);
        $this->assertStringStartsWith('Frente', (string) $items[0]['descricao']);
        $this->assertStringStartsWith('Verso', (string) $items[1]['descricao']);
        $this->assertSame(1920.0, (float) $items[0]['valor_bruto']);
        $this->assertSame(1920.0, (float) $items[1]['valor_bruto']);
        $this->assertSame(3840.0, (float) $ok->json('data.documentos_fiscais.0.envio_hub.valor_total'));
        $previa = $ok->json('data.documentos_fiscais.0.previa.itens');
        $this->assertCount(2, $previa);
        $this->assertSame(1920.0, (float) $previa[0]['valor']);
        $this->assertSame(1920.0, (float) $previa[1]['valor']);
        $infCplMatriz = (string) $ok->json('data.documentos_fiscais.0.envio_hub.informacoes_adicionais_contribuinte');
        $this->assertStringContainsString('Fatura ', $infCplMatriz);
        $this->assertStringNotContainsString('matriz/clichê', $infCplMatriz);
        // FAT comercial continua com 1 linha de etiqueta + matriz (não “FAT por arte”).
        $descricoesFatPa = collect($ok->json('data.itens'))
            ->filter(fn ($i) => ! str_starts_with((string) ($i['descricao'] ?? ''), 'Matriz')
                && ! str_starts_with((string) ($i['descricao'] ?? ''), 'Arte')
                && ! str_starts_with((string) ($i['descricao'] ?? ''), 'Ferramental'))
            ->values();
        $this->assertCount(1, $descricoesFatPa);
    }

    public function test_nfe_um_det_por_modelo_com_bobinas_etiquetadas(): void
    {
        $ped = $this->criarPedidoProduzido([
            'especificacao' => [
                'medida' => '100X50',
                'papel' => 'Couchê',
                'cores' => 4,
                'acabamento' => 'Verniz',
                'tubete' => '3"',
                'etiq_por_rolo' => 1000,
                'saida_etiqueta' => 'ESQUERDA',
                'modelos_composicao' => [
                    ['ordem' => 1, 'nome' => 'Frente', 'percentual' => 50],
                    ['ordem' => 2, 'nome' => 'Verso', 'percentual' => 50],
                ],
            ],
        ]);
        $item = $ped->itens->first();
        $op = \App\Models\OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-NFE-MOD',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'status' => \App\Models\OrdemProducao::STATUS_CONCLUIDA,
            'qtde_planejada' => '10000.0000',
            'qtde_boa' => '10000.0000',
            'qtde_refugo' => '0.0000',
            'resultado_modelos' => [
                ['ordem' => 1, 'nome' => 'Frente', 'qtde_boa' => '5000.0000', 'qtde_refugo' => '0'],
                ['ordem' => 2, 'nome' => 'Verso', 'qtde_boa' => '5000.0000', 'qtde_refugo' => '0'],
            ],
            'concluida_em' => now(),
        ]);
        $emb = \App\Models\PaEmbalagem::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-NFE-MOD',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'ordem_producao_id' => $op->id,
            'status' => \App\Models\PaEmbalagem::STATUS_CONFIRMADA,
            'qtde_etiquetas' => '10000.0000',
            'qtde_bobinas' => 10,
            'qtde_caixas' => 2,
            'etiq_por_rolo' => 1000,
            'rolos_por_caixa' => 5,
            'tubete' => '3"',
            'saida_etiqueta' => 'ESQUERDA',
            'origem' => \App\Models\PaEmbalagem::ORIGEM_MANUAL,
            'confirmada_em' => now(),
        ]);
        for ($i = 1; $i <= 5; $i++) {
            \App\Models\PaEmbalagemBobina::query()->create([
                'empresa_id' => $this->empresa->id,
                'embalagem_id' => $emb->id,
                'sequencia' => $i,
                'codigo' => sprintf('EMB-NFE-MOD-B%03d', $i),
                'qtde_etiquetas' => '1000.0000',
                'modelo_ordem' => 1,
                'modelo_nome' => 'Frente',
            ]);
        }
        for ($i = 6; $i <= 10; $i++) {
            \App\Models\PaEmbalagemBobina::query()->create([
                'empresa_id' => $this->empresa->id,
                'embalagem_id' => $emb->id,
                'sequencia' => $i,
                'codigo' => sprintf('EMB-NFE-MOD-B%03d', $i),
                'qtde_etiquetas' => '1000.0000',
                'modelo_ordem' => 2,
                'modelo_nome' => 'Verso',
            ]);
        }

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar", [
            'nfe_qtde_modo' => 'ROLO',
        ]);
        $ok->assertCreated()->assertJsonPath('data.nfe_qtde_modo', 'ROLO');

        $items = $ok->json('data.documentos_fiscais.0.envio_hub.items');
        $this->assertCount(2, $items);
        $this->assertStringStartsWith('Frente', (string) $items[0]['descricao']);
        $this->assertStringStartsWith('Verso', (string) $items[1]['descricao']);
        $this->assertSame(5.0, (float) $items[0]['quantidade_comercial']);
        $this->assertSame(5.0, (float) $items[1]['quantidade_comercial']);
        $this->assertSame('RL', $items[0]['unidade_comercial']);
        $this->assertSame('RL', $items[1]['unidade_comercial']);
        $this->assertSame(3500.0, (float) $items[0]['valor_bruto'] + (float) $items[1]['valor_bruto']);
        $this->assertSame('5 rolos com 1000 etiquetas', $items[0]['informacoes_adicionais_produto'] ?? null);
        $this->assertSame('5 rolos com 1000 etiquetas', $items[1]['informacoes_adicionais_produto'] ?? null);

        // Estoque / TIT: 1 FAT comercial, valor total intacto.
        $this->assertSame('3500.00', $ok->json('data.valor_bruto'));
        $this->assertCount(1, collect($ok->json('data.itens'))->filter(
            fn ($i) => str_contains((string) ($i['descricao'] ?? ''), '100X50')
        ));
        foreach ($items as $it) {
            $this->assertStringNotContainsString('clichê', mb_strtolower((string) ($it['descricao'] ?? '')));
            $this->assertStringNotContainsString('matriz', mb_strtolower((string) ($it['descricao'] ?? '')));
        }
    }

    public function test_sefaz_fake_emite_nfe_produto(): void
    {
        $this->habilitarSefazFake();

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('AUTORIZADA', $ok->json('data.nf_status'));
        $this->assertSame('AUTORIZADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertSame('SEFAZ', $ok->json('data.documentos_fiscais.0.autorizacao_origem'));
        $this->assertTrue($ok->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertNotNull($ok->json('data.documentos_fiscais.0.chave'));
        $this->assertNotNull($ok->json('data.documentos_fiscais.0.numero'));
        $this->assertTrue($ok->json('data.documentos_fiscais.0.xml_disponivel'));
        $this->assertSame(1, DocumentoFiscalSaida::query()->count());
        // Simples: DANFE ecoa XML sem inventar BC/alíq. ICMS.
        $prevSimples = $ok->json('data.documentos_fiscais.0.previa.itens.0');
        $this->assertSame('0.00', $prevSimples['bc_icms'] ?? null);
        $this->assertSame('0.00', $prevSimples['v_icms'] ?? null);
        $this->assertSame('0.00', $prevSimples['p_icms'] ?? null);
        $this->assertSame('0.00', $prevSimples['v_ipi'] ?? null);
        $this->assertSame('0.00', $prevSimples['p_ipi'] ?? null);
    }

    public function test_download_xml_nfe_oficial_e_bloqueia_sem_xml(): void
    {
        $this->habilitarSefazFake();

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $fatId = (int) $ok->json('data.id');
        $docId = (int) $ok->json('data.documentos_fiscais.0.id');
        $chave = (string) $ok->json('data.documentos_fiscais.0.chave');

        $xml = $this->withHeaders($this->h())
            ->get("/api/v1/faturamentos/{$fatId}/documentos/{$docId}/xml");
        $xml->assertOk();
        $xml->assertHeader('content-type', 'application/xml; charset=utf-8');
        $corpo = $xml->streamedContent();
        $this->assertStringContainsString('nfeProc', $corpo);
        $this->assertStringContainsString($chave, $corpo);
        $this->assertStringContainsString(
            'NFe-'.$chave.'.xml',
            (string) $xml->headers->get('content-disposition')
        );

        $outsider = User::query()->create([
            'codigo' => 'USR-NFE-XML',
            'name' => 'Outra XML',
            'email' => 'outra.xml@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->outraEmp->id,
        ]);
        $outsider->givePermissionTo(['faturamento.ler', 'faturamento.escrever']);
        $outsider->empresas()->attach($this->outraEmp->id, ['padrao' => true]);
        Sanctum::actingAs($outsider);
        $this->withHeaders($this->h($this->outraEmp))
            ->get("/api/v1/faturamentos/{$fatId}/documentos/{$docId}/xml")
            ->assertNotFound();

        Sanctum::actingAs($this->comercial);
        config(['erp.fiscal_emissor' => 'stub', 'erp.stage' => 'local', 'erp.nfe.driver' => 'sefaz']);
        $pedStub = $this->criarPedidoProduzido();
        $stub = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$pedStub->id}/faturar");
        $stub->assertCreated();
        $this->assertFalse($stub->json('data.documentos_fiscais.0.xml_disponivel'));
        $stubFat = (int) $stub->json('data.id');
        $stubDoc = (int) $stub->json('data.documentos_fiscais.0.id');
        $this->withHeaders($this->h())
            ->getJson("/api/v1/faturamentos/{$stubFat}/documentos/{$stubDoc}/xml")
            ->assertStatus(422)
            ->assertJsonValidationErrors(['xml']);
    }

    public function test_endereco_incompleto_nao_envia_nfe_nem_consome_numero(): void
    {
        $this->habilitarSefazFake();
        $this->parceiro->forceFill([
            'logradouro' => null,
            'numero' => null,
            'bairro' => null,
        ])->save();

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('PENDENTE', $ok->json('data.nf_status'));
        $this->assertSame('PLANEJADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertNull($ok->json('data.documentos_fiscais.0.numero'));
        $mensagem = (string) $ok->json('data.documentos_fiscais.0.mensagem');
        $this->assertStringContainsString('Logradouro', $mensagem);
        $this->assertStringContainsString('Número', $mensagem);
        $this->assertStringContainsString('Bairro', $mensagem);

        $payload = DocumentoFiscalSaida::query()->firstOrFail()->payload_json;
        $this->assertIsArray($payload);
        $this->assertArrayNotHasKey('numero_destinatario', $payload);
    }

    public function test_numero_ausente_com_endereco_completo_emite_sn(): void
    {
        $this->habilitarSefazFake();
        $this->parceiro->numero = null;
        $this->parceiro->save();

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('AUTORIZADO', $ok->json('data.documentos_fiscais.0.status'));

        $payload = DocumentoFiscalSaida::query()->firstOrFail()->payload_json;
        $this->assertIsArray($payload);
        $this->assertSame('S/N', $payload['numero_destinatario'] ?? null);
        $this->assertSame('Rua Cliente', $payload['logradouro_destinatario'] ?? null);

        $fat = Faturamento::query()->firstOrFail();
        $fat->load(['transportador', 'itens', 'pedido', 'titulos']);
        $itens = app(FocusPayloadBuilder::class)->itensFiscaisParaPayload($fat->itens);
        $xml = app(NfeXmlBuilder::class)->montar(
            $this->empresa,
            $this->parceiro->fresh(),
            $fat,
            $itens,
            ['serie' => 1, 'numero' => 1],
            2,
        )['xml'];
        $this->assertStringContainsString('<nro>S/N</nro>', $xml);
        $this->assertStringContainsString('<xLgr>Rua Cliente</xLgr>', $xml);
    }

    public function test_stub_local_autoriza_nfse_sem_valor_fiscal(): void
    {
        config([
            'erp.fiscal_emissor' => 'stub',
            'erp.stage' => 'local',
            'erp.nfe.driver' => 'sefaz',
            'erp.nfse.driver' => 'off',
        ]);

        $ped = $this->criarPedidoProduzido([
            'necessidade' => PedidoItem::NEC_SERVICO,
            'familia_fiscal' => 'SVC',
            'descricao' => 'Serviço de impressão',
        ]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('AUTORIZADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertSame('STUB', $ok->json('data.documentos_fiscais.0.autorizacao_origem'));
        $this->assertFalse($ok->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertSame('1.01', $ok->json('data.documentos_fiscais.0.previa.danfse.versao'));
        $this->assertFalse($ok->json('data.documentos_fiscais.0.previa.danfse.layout_oficial'));
        $this->assertNull($ok->json('data.documentos_fiscais.0.previa.danfse.qr_url'));
        $this->assertSame(0, EstoqueMovimento::query()->count());
    }

    public function test_nfse_fake_autoriza_sem_baixar_estoque(): void
    {
        config(['erp.nfse.driver' => 'fake']);

        $ped = $this->criarPedidoProduzido([
            'necessidade' => PedidoItem::NEC_SERVICO,
            'familia_fiscal' => 'SVC',
            'descricao' => 'Serviço de impressão',
        ]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('NFSE', $ok->json('data.documentos_fiscais.0.tipo'));
        $this->assertSame('AUTORIZADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertSame('SEFIN', $ok->json('data.documentos_fiscais.0.autorizacao_origem'));
        $this->assertSame(50, strlen((string) $ok->json('data.documentos_fiscais.0.chave')));
        $this->assertSame(0, EstoqueMovimento::query()->count());
        $this->assertStringContainsString('sem valor fiscal', (string) $ok->json('data.documentos_fiscais.0.mensagem'));
    }

    public function test_servico_fica_planejado_sem_emissao_nfse(): void
    {
        $this->habilitarSefazFake();

        $ped = $this->criarPedidoProduzido([
            'necessidade' => PedidoItem::NEC_SERVICO,
            'familia_fiscal' => 'SVC',
            'descricao' => 'Serviço de impressão',
        ]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('NFSE', $ok->json('data.documentos_fiscais.0.tipo'));
        $this->assertSame('PLANEJADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertStringContainsString('NFS-e', (string) $ok->json('data.documentos_fiscais.0.mensagem'));
    }

    public function test_retry_sefaz_fake_mantem_mesmo_documento(): void
    {
        $this->habilitarSefazFake();

        $ped = $this->criarPedidoProduzido();
        $a = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $a->assertCreated();
        $this->assertSame('AUTORIZADA', $a->json('data.nf_status'));
        $ref = $a->json('data.documentos_fiscais.0.ref');
        $fatId = $a->json('data.id');
        $chave = $a->json('data.documentos_fiscais.0.chave');

        $b = $this->withHeaders($this->h())->postJson("/api/v1/faturamentos/{$fatId}/emitir-nf");
        $b->assertOk();
        $this->assertSame($ref, $b->json('data.documentos_fiscais.0.ref'));
        $this->assertSame($chave, $b->json('data.documentos_fiscais.0.chave'));
        $this->assertSame('AUTORIZADA', $b->json('data.nf_status'));
        $this->assertSame(1, DocumentoFiscalSaida::query()->count());
    }

    public function test_cancelar_e_carta_correcao_sefaz_fake(): void
    {
        $this->habilitarSefazFake();
        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $fatId = $ok->json('data.id');

        $cce = $this->withHeaders($this->h())->postJson("/api/v1/faturamentos/{$fatId}/carta-correcao", [
            'texto' => 'Correcao de endereco do destinatario na nota fiscal.',
        ]);
        $cce->assertOk();
        $this->assertSame('AUTORIZADO', $cce->json('data.evento.status'));

        $canc = $this->withHeaders($this->h())->postJson("/api/v1/faturamentos/{$fatId}/cancelar-nf", [
            'justificativa' => 'Cancelamento de teste homologacao SEFAZ fake.',
        ]);
        $canc->assertOk();
        $this->assertSame('CANCELADO', $canc->json('data.documentos_fiscais.0.status'));
        $this->assertSame('CANCELADA', $canc->json('data.nf_status'));
    }

    public function test_outra_emp_nao_ve_documento(): void
    {
        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $fatId = $ok->json('data.id');

        $outsider = User::query()->create([
            'codigo' => 'USR-NFE2',
            'name' => 'Outra',
            'email' => 'outra.nfe@test.local',
            'password' => bcrypt('secret'),
            'ativo' => true,
            'empresa_default_id' => $this->outraEmp->id,
        ]);
        $outsider->givePermissionTo(['faturamento.ler', 'faturamento.escrever']);
        $outsider->empresas()->attach($this->outraEmp->id, ['padrao' => true]);
        Sanctum::actingAs($outsider);

        $this->withHeaders($this->h($this->outraEmp))
            ->getJson("/api/v1/faturamentos/{$fatId}")
            ->assertNotFound();
        $this->withHeaders($this->h($this->outraEmp))
            ->postJson("/api/v1/faturamentos/{$fatId}/emitir-nf")
            ->assertNotFound();
    }

    public function test_preview_mostra_plano_nfe(): void
    {
        $ped = $this->criarPedidoProduzido();
        $prev = $this->withHeaders($this->h())->getJson("/api/v1/pedidos/{$ped->id}/faturamento-preview");
        $prev->assertOk();
        $this->assertTrue($prev->json('data.apto'));
        $this->assertSame('NFE', $prev->json('data.fiscal.documentos.0.tipo'));
        $this->assertFalse($prev->json('data.fiscal.emissao_automatica'));
    }

    public function test_sem_hub_previa_nfse_sem_im(): void
    {
        $ped = $this->criarPedidoProduzido([
            'necessidade' => PedidoItem::NEC_SERVICO,
            'familia_fiscal' => 'SVC',
            'descricao' => 'Serviço de impressão',
        ]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('NFSE', $ok->json('data.documentos_fiscais.0.tipo'));
        $this->assertSame('PLANEJADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertFalse($ok->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertSame('01423183000110', $ok->json('data.documentos_fiscais.0.envio_hub.cnpj_prestador'));
        $this->assertArrayNotHasKey('numero_dps', $ok->json('data.documentos_fiscais.0.envio_hub'));
        $this->assertArrayNotHasKey('inscricao_municipal_prestador', $ok->json('data.documentos_fiscais.0.envio_hub'));
        $this->assertNull($ok->json('data.documentos_fiscais.0.chave'));
    }

    public function test_stub_autoriza_fluxo_completo_sem_hub_sem_xml(): void
    {
        config(['erp.fiscal_emissor' => 'stub', 'erp.stage' => 'local']);
        Http::fake();

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('AUTORIZADA', $ok->json('data.nf_status'));
        $this->assertTrue($ok->json('data.nf_simulada'));
        $this->assertSame('AUTORIZADO', $ok->json('data.documentos_fiscais.0.status'));
        $this->assertSame('STUB', $ok->json('data.documentos_fiscais.0.autorizacao_origem'));
        $this->assertFalse($ok->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertTrue($ok->json('data.documentos_fiscais.0.previa.simulada'));
        $this->assertNotNull($ok->json('data.documentos_fiscais.0.chave'));
        $this->assertNotNull($ok->json('data.documentos_fiscais.0.numero'));
        $this->assertStringStartsWith('SIM-', (string) $ok->json('data.documentos_fiscais.0.protocolo'));
        $this->assertTrue($ok->json('data.pode_estornar'));
        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertArrayNotHasKey('numero', $payload);
        Http::assertNothingSent();

        $fatId = (int) $ok->json('data.id');
        $est = $this->withHeaders($this->h())->postJson("/api/v1/faturamentos/{$fatId}/estornar", [
            'motivo' => 'Refazer após autorização de teste',
        ]);
        $est->assertOk();
        $this->assertSame('ESTORNADO', $est->json('data.status'));
        $this->assertSame('CANCELADO', DocumentoFiscalSaida::query()->value('status'));
    }

    public function test_stub_ignorado_quando_sefaz_apto(): void
    {
        config(['erp.fiscal_emissor' => 'stub', 'erp.stage' => 'local']);
        $this->habilitarSefazFake();

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('SEFAZ', $ok->json('data.documentos_fiscais.0.autorizacao_origem'));
        $this->assertTrue($ok->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertFalse($ok->json('data.documentos_fiscais.0.previa.simulada'));
        $this->assertNotNull($ok->json('data.documentos_fiscais.0.chave'));
        $this->assertFalse($ok->json('data.nf_simulada'));
    }

    public function test_stub_promove_para_sefaz_com_a_mesma_ref(): void
    {
        config(['erp.fiscal_emissor' => 'stub', 'erp.stage' => 'local', 'erp.nfe.driver' => 'sefaz']);
        $ped = $this->criarPedidoProduzido();
        $a = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $a->assertCreated();
        $ref = $a->json('data.documentos_fiscais.0.ref');
        $fatId = $a->json('data.id');
        $this->assertSame('STUB', $a->json('data.documentos_fiscais.0.autorizacao_origem'));

        $this->habilitarSefazFake();

        $b = $this->withHeaders($this->h())->postJson("/api/v1/faturamentos/{$fatId}/emitir-nf");
        $b->assertOk();
        $this->assertSame($ref, $b->json('data.documentos_fiscais.0.ref'));
        $this->assertSame('SEFAZ', $b->json('data.documentos_fiscais.0.autorizacao_origem'));
        $this->assertTrue($b->json('data.documentos_fiscais.0.previa.oficial'));
        $this->assertNotNull($b->json('data.documentos_fiscais.0.chave'));
        $this->assertSame(1, DocumentoFiscalSaida::query()->count());
        $this->assertFalse($b->json('data.pode_estornar'));
    }

    public function test_stub_morto_em_homolog_e_producao(): void
    {
        config(['erp.fiscal_emissor' => 'stub', 'erp.stage' => 'homolog']);
        $ped = $this->criarPedidoProduzido();
        $hml = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $hml->assertCreated();
        $this->assertSame('PLANEJADO', $hml->json('data.documentos_fiscais.0.status'));
        $this->assertNull($hml->json('data.documentos_fiscais.0.chave'));

        config(['erp.stage' => 'production']);
        $ped2 = $this->criarPedidoProduzido();
        $prod = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped2->id}/faturar");
        $prod->assertCreated();
        $this->assertSame('PLANEJADO', $prod->json('data.documentos_fiscais.0.status'));
        $this->assertNull($prod->json('data.documentos_fiscais.0.chave'));
    }

    public function test_preview_stub_liga_emissao_automatica_de_teste(): void
    {
        config(['erp.fiscal_emissor' => 'stub', 'erp.stage' => 'local']);
        $ped = $this->criarPedidoProduzido();
        $prev = $this->withHeaders($this->h())->getJson("/api/v1/pedidos/{$ped->id}/faturamento-preview");
        $prev->assertOk();
        $this->assertTrue($prev->json('data.fiscal.emissor_teste.ativo'));
        $this->assertTrue($prev->json('data.fiscal.emissao_automatica'));
        $this->assertTrue($prev->json('data.fiscal.apto_cadastro'));
    }

    public function test_retirar_grava_mod_frete_9_sem_transportador(): void
    {
        $ped = $this->criarPedidoProduzido([
            'modo_entrega' => 'RETIRAR',
        ]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated()
            ->assertJsonPath('data.mod_frete', '9')
            ->assertJsonPath('data.transportador_id', null);

        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertSame(9, $payload['modalidade_frete'] ?? null);
        $this->assertArrayNotHasKey('nome_transportador', $payload);
        $ok->assertJsonPath('data.documentos_fiscais.0.previa.transporte.mod_frete', '9')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.mod_frete_label', 'Sem frete')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.nome', null);
    }

    public function test_entrega_propria_mod_frete_0_sem_transportador(): void
    {
        $ped = $this->criarPedidoProduzido([
            'modo_entrega' => 'ENTREGA_PROPRIA',
        ]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated()
            ->assertJsonPath('data.mod_frete', '0')
            ->assertJsonPath('data.transportador_id', null);

        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertSame(0, $payload['modalidade_frete'] ?? null);
        $this->assertArrayNotHasKey('cnpj_transportador', $payload);
    }

    public function test_terceiros_exige_transportador_e_preenche_focus(): void
    {
        $transp = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-TRN01',
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => '11222333000181',
            'razao_social' => 'TRANSPORTADORA SUL LTDA',
            'papel_transportadora' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
            'logradouro' => 'Rua Frete',
            'numero' => '100',
            'bairro' => 'Centro',
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
            'cep' => '38400000',
            'ie' => '123456789',
        ]);

        $ped = $this->criarPedidoProduzido([
            'modo_entrega' => 'ENTREGA_TERCEIROS',
        ]);

        $sem = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar", [
            'mod_frete' => '0',
        ]);
        $sem->assertStatus(422)->assertJsonValidationErrors(['transportador_id']);

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar", [
            'mod_frete' => '0',
            'transportador_id' => $transp->id,
        ]);
        $ok->assertCreated()
            ->assertJsonPath('data.mod_frete', '0')
            ->assertJsonPath('data.transportador_id', $transp->id)
            ->assertJsonPath('data.transportador.razao_social', 'TRANSPORTADORA SUL LTDA');

        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertSame(0, $payload['modalidade_frete'] ?? null);
        $this->assertSame('TRANSPORTADORA SUL LTDA', $payload['nome_transportador'] ?? null);
        $this->assertSame('11222333000181', $payload['cnpj_transportador'] ?? null);
        $this->assertSame('Rua Frete, 100, Centro', $payload['endereco_transportador'] ?? null);
        $this->assertSame('MG', $payload['uf_transportador'] ?? null);

        $ok->assertJsonPath('data.documentos_fiscais.0.previa.transporte.mod_frete', '0')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.mod_frete_label', 'CIF (emitente)')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.nome', 'TRANSPORTADORA SUL LTDA')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.documento', '11222333000181')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.endereco', 'Rua Frete, 100, Centro')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.municipio', 'Uberlandia')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.uf', 'MG')
            ->assertJsonPath('data.documentos_fiscais.0.previa.transporte.ie', '123456789');

        $fat = Faturamento::query()->firstOrFail();
        $fat->load(['transportador', 'itens', 'pedido', 'titulos']);
        $itens = app(FocusPayloadBuilder::class)->itensFiscaisParaPayload($fat->itens);
        $xml = app(NfeXmlBuilder::class)->montar(
            $this->empresa,
            $this->parceiro,
            $fat,
            $itens,
            ['serie' => 1, 'numero' => 1],
            2,
        )['xml'];
        $this->assertStringContainsString(
            '<transporta><CNPJ>11222333000181</CNPJ><xNome>TRANSPORTADORA SUL LTDA</xNome><IE>123456789</IE><xEnder>Rua Frete, 100, Centro</xEnder><xMun>Uberlandia</xMun><UF>MG</UF></transporta>',
            $xml,
        );
    }

    public function test_terceiros_herda_transportador_e_fob_do_snapshot_orc(): void
    {
        $transp = Parceiro::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'PAR-TRN02',
            'tipo_pessoa' => 'PJ',
            'cnpj_cpf' => '22333444000192',
            'razao_social' => 'TRANSPORTADORA NORTE LTDA',
            'papel_transportadora' => true,
            'situacao' => 'ATIVO',
            'is_prospect' => false,
            'municipio' => 'Uberlandia',
            'uf' => 'MG',
        ]);

        $ped = $this->criarPedidoProduzido([
            'modo_entrega' => 'ENTREGA_TERCEIROS',
            'mod_frete' => '1',
            'transportador_id' => $transp->id,
            'transportador_nome' => 'TRANSPORTADORA NORTE LTDA',
        ]);

        $prev = $this->withHeaders($this->h())->getJson("/api/v1/pedidos/{$ped->id}/faturamento-preview");
        $prev->assertOk()
            ->assertJsonPath('data.transporte.mod_frete', '1')
            ->assertJsonPath('data.transporte.transportador_id', $transp->id)
            ->assertJsonPath('data.transporte.do_orcamento', true);

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar", []);
        $ok->assertCreated()
            ->assertJsonPath('data.mod_frete', '1')
            ->assertJsonPath('data.transportador_id', $transp->id);
    }

    public function test_volumes_caixas_na_nfe_quando_embalagem_confirmada(): void
    {
        $ped = $this->criarPedidoProduzido();
        $item = $ped->itens->first();
        $op = \App\Models\OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-NFE-VOL',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'status' => \App\Models\OrdemProducao::STATUS_CONCLUIDA,
            'qtde_planejada' => '10000.0000',
            'qtde_boa' => '10000.0000',
            'qtde_refugo' => '0.0000',
            'concluida_em' => now(),
        ]);
        \App\Models\PaEmbalagem::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-NFE-1',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'ordem_producao_id' => $op->id,
            'status' => \App\Models\PaEmbalagem::STATUS_CONFIRMADA,
            'qtde_etiquetas' => '10000.0000',
            'qtde_bobinas' => 10,
            'qtde_caixas' => 3,
            'etiq_por_rolo' => 1000,
            'rolos_por_caixa' => 4,
            'tubete' => '3"',
            'saida_etiqueta' => 'ESQUERDA',
            'origem' => \App\Models\PaEmbalagem::ORIGEM_MANUAL,
            'confirmada_em' => now(),
        ]);

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();

        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertSame([
            [
                'quantidade' => '3',
                'especie' => 'CAIXA',
                'marca' => 'RLP',
                'numeracao' => '1-3',
            ],
        ], $payload['volumes'] ?? null);

        $this->assertSame('ROLO', Faturamento::query()->first()?->nfe_qtde_modo);
        $this->assertSame(10.0, (float) ($payload['items'][0]['quantidade_comercial'] ?? 0));
        $this->assertSame('RL', $payload['items'][0]['unidade_comercial'] ?? null);

        $infAd = $payload['items'][0]['informacoes_adicionais_produto'] ?? null;
        $this->assertIsString($infAd);
        // Sem bobinas no create: fallback etiq_por_rolo → só composição.
        $this->assertSame('10 rolos com 1000 etiquetas', $infAd);

        $infCpl = (string) ($payload['informacoes_adicionais_contribuinte'] ?? '');
        $this->assertStringContainsString('Pedido ', $infCpl);
        $this->assertStringContainsString('Fatura ', $infCpl);
        $this->assertStringNotContainsString('BOB', $infCpl);
        $this->assertStringNotContainsString(' CX', $infCpl);
        $this->assertStringNotContainsString('etiquetas', $infCpl);
        $this->assertStringNotContainsString('matriz/clichê', $infCpl);
        $this->assertStringNotContainsString('por fora do valor da nota', $infCpl);

        $previaInf = $ok->json('data.documentos_fiscais.0.previa.itens.0.informacoes_adicionais');
        $this->assertIsString($previaInf);
        $this->assertSame('10 rolos com 1000 etiquetas', $previaInf);
        $this->assertSame('RL', $ok->json('data.documentos_fiscais.0.previa.itens.0.unidade'));
        $this->assertSame(
            [[
                'quantidade' => '3',
                'especie' => 'CAIXA',
                'marca' => 'RLP',
                'numeracao' => '1-3',
            ]],
            $ok->json('data.documentos_fiscais.0.previa.volumes')
        );
    }

    public function test_preview_expoe_modalidade_nfe_qtde_e_faturar_aceita_override(): void
    {
        $ped = $this->criarPedidoProduzido([
            'valor_total' => '7000.00',
        ]);
        $item = $ped->itens->first();
        $item->qtde_pedida = '20000.0000';
        $item->qtde_produzida = '20000.0000';
        $item->qtde_faturavel = '20000.0000';
        $item->valor_total = '7000.00';
        $item->save();

        $op = \App\Models\OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-NFE-MODO',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'status' => \App\Models\OrdemProducao::STATUS_CONCLUIDA,
            'qtde_planejada' => '20000.0000',
            'qtde_boa' => '20000.0000',
            'qtde_refugo' => '0.0000',
            'concluida_em' => now(),
        ]);
        \App\Models\PaEmbalagem::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-NFE-MODO',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'ordem_producao_id' => $op->id,
            'status' => \App\Models\PaEmbalagem::STATUS_CONFIRMADA,
            'qtde_etiquetas' => '20000.0000',
            'qtde_bobinas' => 20,
            'qtde_caixas' => 2,
            'etiq_por_rolo' => 1000,
            'rolos_por_caixa' => 10,
            'tubete' => '3"',
            'saida_etiqueta' => 'ESQUERDA',
            'origem' => \App\Models\PaEmbalagem::ORIGEM_MANUAL,
            'confirmada_em' => now(),
        ]);

        $prev = $this->withHeaders($this->h())->getJson("/api/v1/pedidos/{$ped->id}/faturamento-preview");
        $prev->assertOk()
            ->assertJsonPath('data.pode_escolher_nfe_qtde_modo', true)
            ->assertJsonPath('data.nfe_qtde_modo_sugerido', 'ROLO')
            ->assertJsonPath('data.nfe_qtde_modo_opcoes.0.value', 'ROLO')
            ->assertJsonPath('data.nfe_qtde_modo_opcoes.1.value', 'ETIQUETA')
            ->assertJsonPath('data.embalagem.qtde_bobinas', 20)
            ->assertJsonPath('data.embalagem.qtde_caixas', 2);

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar", [
            'nfe_qtde_modo' => 'ETIQUETA',
        ]);
        $ok->assertCreated()
            ->assertJsonPath('data.nfe_qtde_modo', 'ETIQUETA');

        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertSame([
            [
                'quantidade' => '2',
                'especie' => 'CAIXA',
                'marca' => 'RLP',
                'numeracao' => '1-2',
            ],
        ], $payload['volumes'] ?? null);
        $this->assertSame(20000.0, (float) ($payload['items'][0]['quantidade_comercial'] ?? 0));
        $this->assertNotSame('RL', $payload['items'][0]['unidade_comercial'] ?? null);

        $fat = Faturamento::query()->first();
        $this->assertNotNull($fat);
        $linha = $fat->itens()->first();
        $this->assertNotNull($linha);
        $this->assertSame(20000.0, (float) $linha->qtde);
        $this->assertNotSame('RL', (string) $linha->unidade);
    }

    public function test_faturar_rolo_sem_embalagem_rejeita_e_default_com_embalagem_grava_rolo(): void
    {
        $semEmb = $this->criarPedidoProduzido();
        $rej = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$semEmb->id}/faturar", [
            'nfe_qtde_modo' => 'ROLO',
        ]);
        $rej->assertStatus(422)->assertJsonValidationErrors(['nfe_qtde_modo']);

        $ped = $this->criarPedidoProduzido();
        $item = $ped->itens->first();
        $op = \App\Models\OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-NFE-ROLO',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'status' => \App\Models\OrdemProducao::STATUS_CONCLUIDA,
            'qtde_planejada' => '10000.0000',
            'qtde_boa' => '10000.0000',
            'qtde_refugo' => '0.0000',
            'concluida_em' => now(),
        ]);
        \App\Models\PaEmbalagem::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-NFE-ROLO',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'ordem_producao_id' => $op->id,
            'status' => \App\Models\PaEmbalagem::STATUS_CONFIRMADA,
            'qtde_etiquetas' => '10000.0000',
            'qtde_bobinas' => 10,
            'qtde_caixas' => 2,
            'etiq_por_rolo' => 1000,
            'rolos_por_caixa' => 5,
            'tubete' => '3"',
            'saida_etiqueta' => 'ESQUERDA',
            'origem' => \App\Models\PaEmbalagem::ORIGEM_MANUAL,
            'confirmada_em' => now(),
        ]);

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar", [
            'nfe_qtde_modo' => 'ROLO',
        ]);
        $ok->assertCreated()
            ->assertJsonPath('data.nfe_qtde_modo', 'ROLO');

        $payload = DocumentoFiscalSaida::query()->first()?->payload_json ?? [];
        $this->assertSame(10.0, (float) ($payload['items'][0]['quantidade_comercial'] ?? 0));
        $this->assertSame('RL', $payload['items'][0]['unidade_comercial'] ?? null);
        $this->assertSame([
            [
                'quantidade' => '2',
                'especie' => 'CAIXA',
                'marca' => 'RLP',
                'numeracao' => '1-2',
            ],
        ], $payload['volumes'] ?? null);
    }

    public function test_peso_da_nota_usa_m2_travado_e_160_gramas(): void
    {
        $ped = $this->criarPedidoProduzido([
            'especificacao' => [
                'medida' => '100X50',
                'papel' => 'PAPEL COUCHE TESTE 80G',
                'cores' => 4,
                'acabamento' => 'Verniz',
            ],
        ]);
        $snap = $ped->snapshot;
        $snap['faixa']['m2'] = '50';
        $ped->snapshot = $snap;
        $ped->save();

        $papel = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'MP-PAP-NFE',
            'familia' => 'MP',
            'grupo' => 'MP-PAP',
            'descricao_fiscal' => 'PAPEL COUCHE TESTE 80G',
            'unidade_comercial' => 'M2',
            'unidade_interna' => 'M2',
            'fator_conversao' => '1',
            'ncm' => '48114190',
            'situacao' => 'ATIVO',
            'atributos' => ['gramatura_g_m2' => '80'],
        ]);
        $item = $ped->itens->first();
        $espec = is_array($item->especificacao) ? $item->especificacao : [];
        $espec['papel_produto_id'] = $papel->id;
        $item->especificacao = $espec;
        $item->save();

        $prev = $this->withHeaders($this->h())->getJson("/api/v1/pedidos/{$ped->id}/faturamento-preview");
        $prev->assertOk()
            ->assertJsonPath('data.volumes.peso_liquido', '8.000')
            ->assertJsonPath('data.volumes.peso_bruto', '8.000');

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();

        $vol = $ok->json('data.documentos_fiscais.0.previa.volumes.0');
        $this->assertSame('8.000', $vol['peso_liquido'] ?? null);
        $this->assertSame('8.000', $vol['peso_bruto'] ?? null);
        $this->assertSame('RLP', $vol['marca'] ?? null);
        $this->assertArrayNotHasKey('codigo_antt', $vol);

        $fat = Faturamento::query()->firstOrFail();
        $fat->load(['itens', 'pedido', 'titulos']);
        $itens = app(FocusPayloadBuilder::class)->itensFiscaisParaPayload($fat->itens);
        $xml = app(NfeXmlBuilder::class)->montar(
            $this->empresa,
            $this->parceiro,
            $fat,
            $itens,
            ['serie' => 1, 'numero' => 1],
            2,
        )['xml'];
        $this->assertStringContainsString('<pesoL>8.000</pesoL>', $xml);
        $this->assertStringContainsString('<pesoB>8.000</pesoB>', $xml);
    }

    public function test_desconto_no_xml_respeita_ordem_xsd_e_vitem_transicao_2026(): void
    {
        // Sem SEFAZ fake: só fatura + remonta XML (não altera driver/stage dos outros testes).
        $ped = $this->criarPedidoProduzido(['desconto' => '10.00']);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('10.00', $ok->json('data.valor_desconto'));
        $this->assertSame('3490.00', $ok->json('data.documentos_fiscais.0.previa.impostos.v_nf_tot'));

        $fat = Faturamento::query()->firstOrFail();
        $fat->load(['transportador', 'itens', 'pedido', 'titulos']);
        $itens = app(FocusPayloadBuilder::class)->itensFiscaisParaPayload($fat->itens);
        $xml = app(NfeXmlBuilder::class)->montar(
            $this->empresa,
            $this->parceiro->fresh(),
            $fat,
            $itens,
            ['serie' => 1, 'numero' => 1],
            2,
        )['xml'];

        $this->assertMatchesRegularExpression(
            '/<vProd>3500\.00<\/vProd><cEANTrib>SEM GTIN<\/cEANTrib><uTrib>[^<]+<\/uTrib><qTrib>[^<]+<\/qTrib><vUnTrib>[^<]+<\/vUnTrib><vDesc>10\.00<\/vDesc><indTot>1<\/indTot>/',
            $xml,
        );
        $this->assertStringContainsString('<vDesc>10.00</vDesc>', $xml);
        $this->assertStringContainsString('<vNF>3490.00</vNF>', $xml);
        $this->assertStringContainsString('<vItem>3490.00</vItem>', $xml);
        $this->assertStringContainsString('<vNFTot>3490.00</vNFTot>', $xml);
        $this->assertStringContainsString('<vCBS>', $xml);
        // 2026: vItem não pode ser base+IBS+CBS (3490+3.49+31.41).
        $this->assertStringNotContainsString('<vItem>3524.90</vItem>', $xml);
    }

    public function test_peso_bruto_soma_tubete_e_caixa_cadastrados(): void
    {
        $tubete = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-TUB-NFE',
            'familia' => 'EMB',
            'grupo' => 'EMB-TUB',
            'descricao_fiscal' => 'TUBETE 3 POLEGADAS',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'ncm' => '48229000',
            'situacao' => 'ATIVO',
            'atributos' => ['peso_kg' => '0.050', 'diametro_pol' => '3"'],
        ]);
        $caixa = Produto::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-CX-NFE',
            'familia' => 'EMB',
            'grupo' => 'EMB-CX',
            'descricao_fiscal' => 'CAIXA TESTE',
            'unidade_comercial' => 'UN',
            'unidade_interna' => 'UN',
            'fator_conversao' => '1',
            'ncm' => '48191000',
            'situacao' => 'ATIVO',
            'atributos' => [
                'peso_kg' => '0.200',
                'comp_mm' => '250',
                'larg_mm' => '200',
                'alt_mm' => '200',
            ],
        ]);

        $ped = $this->criarPedidoProduzido([
            'especificacao' => [
                'medida' => '100X50',
                'papel' => 'Couchê',
                'tubete' => '3"',
                'tubete_produto_id' => $tubete->id,
                'faixa' => ['m2' => '50'],
            ],
        ]);
        $item = $ped->itens->first();
        $op = \App\Models\OrdemProducao::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'OP-2026-NFE-PESO',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'status' => \App\Models\OrdemProducao::STATUS_CONCLUIDA,
            'qtde_planejada' => '10000.0000',
            'qtde_boa' => '10000.0000',
            'qtde_refugo' => '0.0000',
            'concluida_em' => now(),
        ]);
        \App\Models\PaEmbalagem::query()->create([
            'empresa_id' => $this->empresa->id,
            'codigo' => 'EMB-NFE-PESO',
            'pedido_id' => $ped->id,
            'pedido_item_id' => $item->id,
            'ordem_producao_id' => $op->id,
            'status' => \App\Models\PaEmbalagem::STATUS_CONFIRMADA,
            'qtde_etiquetas' => '10000.0000',
            'qtde_bobinas' => 10,
            'qtde_caixas' => 3,
            'etiq_por_rolo' => 1000,
            'rolos_por_caixa' => 4,
            'tubete' => '3"',
            'caixa_produto_id' => $caixa->id,
            'origem' => \App\Models\PaEmbalagem::ORIGEM_MANUAL,
            'confirmada_em' => now(),
        ]);

        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();

        $vol = $ok->json('data.documentos_fiscais.0.previa.volumes.0');
        $this->assertSame('8.000', $vol['peso_liquido'] ?? null);
        $this->assertSame('9.100', $vol['peso_bruto'] ?? null);
    }

    public function test_fase0_crt_regime_normal_bloqueia_emissao(): void
    {
        $this->habilitarSefazFake();
        $this->empresa->crt = 3;
        $this->empresa->regime = 'LUCRO_REAL';
        $this->empresa->save();

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('PLANEJADO', $ok->json('data.documentos_fiscais.0.status'));
        $msg = (string) $ok->json('data.documentos_fiscais.0.mensagem');
        $this->assertStringContainsString('perfil fiscal', $msg);
        $this->assertStringContainsString('CRT 3', $msg);
    }

    public function test_fase1_crt3_com_perfil_ativo_emite(): void
    {
        $this->habilitarSefazFake();
        $this->empresa->crt = 3;
        $this->empresa->regime = 'LUCRO_REAL';
        $this->empresa->save();

        app(\App\Services\Fiscal\PerfilFiscalSeedService::class)->ensureCanonicos($this->empresa);
        app(\App\Services\Fiscal\PerfilFiscalService::class)->upsertRegimeNormal($this->empresa, [
            'finalidade' => 'VENDA_PA',
            'cst_icms' => '00',
            'p_icms' => '18.0000',
            'cst_pis' => '01',
            'p_pis' => '0.65',
            'cst_cofins' => '01',
            'p_cofins' => '3',
            'cst_ipi' => '53',
            'c_enq' => '999',
            'p_ipi' => '0',
            'ativo' => true,
        ]);

        $ped = $this->criarPedidoProduzido();
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('AUTORIZADO', $ok->json('data.documentos_fiscais.0.status'));

        // Prévia DANFE ecoa o mesmo ICMS do XML (perfil CST 00 / 18%).
        $item = $ok->json('data.documentos_fiscais.0.previa.itens.0');
        $this->assertSame('00', $item['csosn'] ?? null);
        $this->assertSame('18.00', $item['p_icms'] ?? null);
        $this->assertSame('53', $item['cst_ipi'] ?? null);
        $this->assertSame('0.00', $item['p_ipi'] ?? null);
        $this->assertSame('0.00', $item['v_ipi'] ?? null);
        $bc = (string) ($item['bc_icms'] ?? '');
        $vIcms = (string) ($item['v_icms'] ?? '');
        $this->assertNotSame('', $bc);
        $this->assertNotSame('0.00', $bc);
        $esperado = \App\Support\PadraoDecimal::roundHalfUp(
            bcmul($bc, bcdiv('18', '100', 8), 8),
            \App\Support\PadraoDecimal::SCALE_MONEY
        );
        $this->assertSame($esperado, $vIcms);
    }

    public function test_fase0_ncm_ausente_bloqueia_emissao(): void
    {
        $this->habilitarSefazFake();

        $ped = $this->criarPedidoProduzido(['ncm' => '']);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('PLANEJADO', $ok->json('data.documentos_fiscais.0.status'));
        $msg = (string) $ok->json('data.documentos_fiscais.0.mensagem');
        $this->assertStringContainsString('NCM de 8 dígitos', $msg);
    }

    public function test_fase0_sku_ausente_bloqueia_emissao(): void
    {
        $this->habilitarSefazFake();

        $ped = $this->criarPedidoProduzido(['produto_pa_id' => null]);
        $ok = $this->withHeaders($this->h())->postJson("/api/v1/pedidos/{$ped->id}/faturar");
        $ok->assertCreated();
        $this->assertSame('PLANEJADO', $ok->json('data.documentos_fiscais.0.status'));
        $msg = (string) $ok->json('data.documentos_fiscais.0.mensagem');
        $this->assertStringContainsString('sem SKU', $msg);
    }
}
