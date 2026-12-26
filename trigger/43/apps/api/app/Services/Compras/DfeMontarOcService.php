<?php

namespace App\Services\Compras;

use App\Models\DfeDocumento;
use App\Models\Empresa;
use App\Models\OrdemCompra;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\ProdutoFornecedorCodigo;
use App\Services\Comercial\FacaAmolacaoService;
use App\Services\Fiscal\NfeCompraExtractor;
use App\Support\NfeExactDimensoes;
use App\Support\PadraoDecimal;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/**
 * Monta OC a partir do XML da caixa DF-e (sugestão + humano).
 * Fluxo: create RASCUNHO → formaliza ABERTA (enviar) → amarra o mesmo documento.
 * Não chama receber() — estoque/TIT só na conferência.
 * Norma: ADR_CAIXA_DFE_NFE_DESTINADAS · ADR_OC_RASCUNHO_ENVIO · ADR_ENTRADA_XML_ASSIST.
 */
class DfeMontarOcService
{
    public function __construct(
        private readonly NfeCompraExtractor $extractor,
        private readonly OrdemCompraService $ordens,
        private readonly DfeCaixaService $caixa,
        private readonly DfeAmarrarService $amarrar,
        private readonly DfeFornecedorCadastroService $fornecedorCadastro,
        private readonly DfeTransportadorCadastroService $transportadorCadastro,
        private readonly FacaAmolacaoService $amolacoes,
    ) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Empresa $empresa, DfeDocumento $doc): array
    {
        $this->assertDocEmpresa($empresa, $doc);
        $this->assertXmlDisponivel($doc);
        $this->amolacoes->assertDfeNaoEntraComoCompra($doc);

        $compra = $this->extrairCompra($doc);
        $avisos = [];
        $bloqueios = [];

        $emitCnpj = $this->digits((string) (($compra['emit']['cnpj_cpf'] ?? '') ?: ''));
        $mapaF = $this->fornecedorCadastro->mapaPorCnpj($empresa, [$doc]);
        $fornecedorInfo = $this->fornecedorCadastro->resolverFornecedor($doc, $mapaF);
        $fornecedor = isset($fornecedorInfo['parceiro_id']) && $fornecedorInfo['parceiro_id']
            ? Parceiro::query()->where('empresa_id', $empresa->id)->find((int) $fornecedorInfo['parceiro_id'])
            : null;

        if ($fornecedor === null || ($fornecedorInfo['status'] ?? '') !== DfeFornecedorCadastroService::STATUS_CADASTRADO) {
            $bloqueios[] = 'Cadastre o fornecedor (emitente) a partir do XML antes de montar a OC.';
        }

        $mapaT = $this->transportadorCadastro->mapaPorCnpj($empresa, [$doc]);
        $transportadorInfo = $this->transportadorCadastro->resolver($doc, $mapaT);
        $transportadorId = ($transportadorInfo['status'] ?? '') === DfeTransportadorCadastroService::STATUS_CADASTRADO
            ? ($transportadorInfo['parceiro_id'] ?? null)
            : null;

        $modXml = isset($compra['transporte']['mod_frete'])
            ? (string) $compra['transporte']['mod_frete']
            : null;
        [$modFrete, $avisoFrete] = $this->resolverModFrete($modXml, $transportadorId !== null);
        if ($avisoFrete !== null) {
            $avisos[] = $avisoFrete;
        }

        $itens = $this->agruparItens($empresa, $fornecedor, $compra['itens'] ?? []);
        $linhasOk = 0;
        $linhasSemSku = 0;
        $valorMercadoria = '0';
        foreach ($itens as $item) {
            if ($item['status'] === 'ok') {
                $linhasOk++;
                $valorMercadoria = bcadd(
                    $valorMercadoria,
                    (string) $item['valor_total'],
                    PadraoDecimal::SCALE_MONEY,
                );
            } elseif ($item['status'] === 'unidade_incompativel') {
                $bloqueios[] = (string) ($item['bloqueio'] ?? 'SKU incompatível com a unidade da NF.');
            } else {
                $linhasSemSku++;
            }
            foreach ($item['avisos'] ?? [] as $avisoItem) {
                $avisos[] = $avisoItem;
            }
        }
        $valorMercadoria = PadraoDecimal::roundHalfUp($valorMercadoria, PadraoDecimal::SCALE_MONEY);

        if ($linhasOk === 0 && ! $this->temBloqueioUnidade($itens)) {
            $bloqueios[] = $linhasSemSku > 0
                ? 'Nenhum item tem SKU (de-para cProd). Cadastre o produto a partir da NF antes de montar a OC.'
                : 'A NF-e não tem itens utilizáveis para montar a OC.';
        } elseif ($linhasSemSku > 0) {
            $avisos[] = sprintf(
                '%d linha(s) sem SKU serão omitidas na OC — cadastre o de-para depois se precisar.',
                $linhasSemSku,
            );
        }

        $dest = preg_replace('/\D/', '', (string) ($compra['dest_cnpj'] ?? $compra['dest_cpf'] ?? '')) ?: '';
        $cnpjEmp = preg_replace('/\D/', '', (string) $empresa->cnpj) ?: '';
        if ($dest !== '' && $cnpjEmp !== '' && $dest !== $cnpjEmp) {
            $avisos[] = "Destinatário da NF ({$dest}) ≠ CNPJ da EMP ({$cnpjEmp}).";
        }

        $previsao = null;
        $ideExtra = $compra['ide_extra'] ?? null;
        if (is_array($ideExtra) && ! empty($ideExtra['d_prev_entrega'])) {
            $previsao = substr((string) $ideExtra['d_prev_entrega'], 0, 10);
        }

        $podeCriar = $bloqueios === [];

        return [
            'pode_criar' => $podeCriar,
            'bloqueios' => $bloqueios,
            'avisos' => $avisos,
            'documento' => $this->caixa->toOut($doc),
            'nf' => [
                'chave' => $compra['chave_nfe'] ?? $doc->chave,
                'numero' => $compra['numero'] ?? $doc->numero,
                'serie' => $compra['serie'] ?? $doc->serie,
                'data_emissao' => $compra['data_emissao'] ?? optional($doc->data_emissao)?->format('Y-m-d'),
                'valor_nf' => $compra['valor_nf'] ?? $doc->valor_total,
            ],
            'fornecedor' => [
                'status' => $fornecedorInfo['status'] ?? null,
                'id' => $fornecedor?->id,
                'codigo' => $fornecedor?->codigo,
                'razao_social' => $fornecedor?->razao_social ?? ($compra['emit']['razao_social'] ?? null),
                'cnpj_cpf' => $emitCnpj !== '' ? $emitCnpj : ($doc->emit_cnpj ?? null),
                'pode_cadastrar' => (bool) ($fornecedorInfo['pode_cadastrar'] ?? false),
            ],
            'transportador' => [
                'status' => $transportadorInfo['status'] ?? null,
                'id' => $transportadorId,
                'codigo' => $transportadorInfo['codigo'] ?? null,
                'razao_social' => $transportadorInfo['razao_social'] ?? ($compra['transporte']['transporta']['nome'] ?? null),
            ],
            'mod_frete' => $modFrete,
            'mod_frete_xml' => $modXml,
            'previsao_entrega' => $previsao,
            'itens' => $itens,
            'resumo' => [
                'linhas_ok' => $linhasOk,
                'linhas_sem_sku' => $linhasSemSku,
                'valor_mercadoria' => $valorMercadoria,
            ],
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides  opcional: transportador_id, mod_frete, previsao_entrega, observacao
     * @return array{
     *   ordem_compra: array<string, mixed>,
     *   documento: array<string, mixed>,
     *   preview: array<string, mixed>
     * }
     */
    public function commit(Empresa $empresa, DfeDocumento $doc, array $overrides = []): array
    {
        $preview = $this->preview($empresa, $doc);

        if (! $preview['pode_criar']) {
            throw ValidationException::withMessages([
                'dfe' => $preview['bloqueios'] !== []
                    ? $preview['bloqueios']
                    : ['Não é possível montar a OC a partir desta NF-e.'],
            ]);
        }

        $fornecedorId = (int) ($preview['fornecedor']['id'] ?? 0);
        if ($fornecedorId < 1) {
            throw ValidationException::withMessages([
                'fornecedor' => ['Fornecedor não resolvido.'],
            ]);
        }

        $itensOc = [];
        foreach ($preview['itens'] as $item) {
            if (($item['status'] ?? '') !== 'ok' || empty($item['produto_id'])) {
                continue;
            }
            $linha = [
                'produto_id' => (int) $item['produto_id'],
                'valor_unitario' => (string) $item['valor_unitario'],
                'unidade' => $item['u_com'] ?? null,
            ];
            $composicao = $item['composicao'] ?? [];
            if (is_array($composicao) && $composicao !== []) {
                $linha['composicao'] = $composicao;
            } else {
                $linha['qtde_pedida'] = (string) $item['qtde_pedida'];
            }
            $itensOc[] = $linha;
        }

        if ($itensOc === []) {
            throw ValidationException::withMessages([
                'itens' => ['Nenhum item com SKU para incluir na OC.'],
            ]);
        }

        $modFrete = array_key_exists('mod_frete', $overrides) && $overrides['mod_frete'] !== null && $overrides['mod_frete'] !== ''
            ? (string) $overrides['mod_frete']
            : (string) $preview['mod_frete'];

        $transportadorId = array_key_exists('transportador_id', $overrides)
            ? ($overrides['transportador_id'] !== null ? (int) $overrides['transportador_id'] : null)
            : ($preview['transportador']['id'] ?? null);

        if ($modFrete === OrdemCompra::MOD_FRETE_FOB && ($transportadorId === null || $transportadorId < 1)) {
            // Não bloqueia o go-live: cai para CIF com aviso já exposto no preview.
            $modFrete = OrdemCompra::MOD_FRETE_CIF;
            $transportadorId = null;
        }

        $chave = (string) ($preview['nf']['chave'] ?? $doc->chave ?? '');
        $numero = (string) ($preview['nf']['numero'] ?? '');
        $obsBase = sprintf(
            'Montada a partir da NF-e%s%s (caixa). Formalizada e vinculada para conferência — receber na OC.',
            $numero !== '' ? " nº {$numero}" : '',
            strlen(preg_replace('/\D/', '', $chave) ?: '') === 44
                ? ' chave '.preg_replace('/\D/', '', $chave)
                : '',
        );
        $obsExtra = isset($overrides['observacao']) ? trim((string) $overrides['observacao']) : '';
        $observacao = $obsExtra !== '' ? $obsBase.' '.$obsExtra : $obsBase;

        $payload = [
            'fornecedor_id' => $fornecedorId,
            'origem' => OrdemCompra::ORIGEM_XML,
            'mod_frete' => $modFrete,
            'transportador_id' => $transportadorId,
            'previsao_entrega' => $overrides['previsao_entrega']
                ?? $preview['previsao_entrega']
                ?? null,
            'observacao' => mb_substr($observacao, 0, 2000),
            'itens' => $itensOc,
        ];

        // NF já existe: rascunho “enviar ao fornecedor” é atrito. Formaliza ABERTA + amarra.
        // Transação única: não deixa OC ABERTA órfã se o vínculo falhar.
        return DB::transaction(function () use ($empresa, $doc, $payload, $preview) {
            $criada = $this->ordens->create($empresa, $payload);
            $oc = OrdemCompra::query()->findOrFail((int) $criada['id']);
            $ordemCompra = $this->ordens->enviar($oc, $empresa, false);
            $documento = $this->amarrar->amarrar($empresa, $doc->fresh(), $oc->fresh());

            return [
                'ordem_compra' => $ordemCompra,
                'documento' => $documento,
                'preview' => $preview,
            ];
        });
    }

    private function assertDocEmpresa(Empresa $empresa, DfeDocumento $doc): void
    {
        if ($doc->empresa_id !== $empresa->id) {
            abort(404);
        }
    }

    private function assertXmlDisponivel(DfeDocumento $doc): void
    {
        if ($doc->situacao === DfeDocumento::SITUACAO_RECEBIDA) {
            throw ValidationException::withMessages([
                'dfe' => ['Documento já recebido — OC não é remontada por aqui.'],
            ]);
        }
        if ($doc->situacao === DfeDocumento::SITUACAO_AMARRADA) {
            $ocVinculada = $doc->ordem_compra_id
                ? OrdemCompra::query()->find((int) $doc->ordem_compra_id)
                : null;
            // Vínculo morto (OC cancelada/apagada): libera para remontar com composição Exact.
            if ($ocVinculada === null || $ocVinculada->status === OrdemCompra::STATUS_CANCELADA) {
                $empresa = Empresa::query()->findOrFail((int) $doc->empresa_id);
                $this->amarrar->desamarrar($empresa, $doc);
                $doc->refresh();
            } else {
                throw ValidationException::withMessages([
                    'dfe' => ['NF-e já vinculada a uma OC. Cancele a ordem (libera a NF) ou abra-a para conferir/receber.'],
                ]);
            }
        }
        if ($doc->situacao === DfeDocumento::SITUACAO_SEM_INTERESSE) {
            throw ValidationException::withMessages([
                'dfe' => ['Documento marcado como sem interesse.'],
            ]);
        }
        if (! $doc->temXml()) {
            throw ValidationException::withMessages([
                'dfe' => ['XML completo necessário. Use Buscar XML ou Depositar XML.'],
            ]);
        }
    }

    /**
     * @return array<string, mixed>
     */
    private function extrairCompra(DfeDocumento $doc): array
    {
        $xml = Storage::disk((string) config('erp.dfe.xml_disk', 'local'))->get((string) $doc->xml_path);
        if (! is_string($xml) || trim($xml) === '') {
            throw ValidationException::withMessages([
                'dfe' => ['Arquivo XML não encontrado no cofre.'],
            ]);
        }

        try {
            return $this->extractor->extractCompra($xml);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                'dfe' => ['XML inválido: '.$e->getMessage()],
            ]);
        }
    }

    /**
     * @param  list<array<string, mixed>>  $itensXml
     * @return list<array<string, mixed>>
     */
    private function agruparItens(Empresa $empresa, ?Parceiro $fornecedor, array $itensXml): array
    {
        /** @var array<string, array<string, mixed>> $map */
        $map = [];

        foreach ($itensXml as $item) {
            $cProd = trim((string) ($item['c_prod'] ?? ''));
            if ($cProd === '') {
                continue;
            }
            $key = mb_strtoupper($cProd);
            $qCom = PadraoDecimal::parseStrict($item['q_com'] ?? '0', PadraoDecimal::SCALE_QTY) ?? '0';
            $vProd = PadraoDecimal::parseStrict($item['v_prod'] ?? '0', PadraoDecimal::SCALE_MONEY) ?? '0';

            if (! isset($map[$key])) {
                $map[$key] = [
                    'c_prod' => $cProd,
                    'x_prod' => isset($item['x_prod']) ? (string) $item['x_prod'] : null,
                    'ncm' => isset($item['ncm']) ? (string) $item['ncm'] : null,
                    'u_com' => isset($item['u_com']) ? (string) $item['u_com'] : null,
                    'qtde_pedida' => $qCom,
                    'valor_total' => $vProd,
                    'qtd_dets' => 1,
                    'inf_ads' => [],
                ];
            } else {
                $map[$key]['qtde_pedida'] = bcadd(
                    (string) $map[$key]['qtde_pedida'],
                    $qCom,
                    PadraoDecimal::SCALE_QTY,
                );
                $map[$key]['valor_total'] = bcadd(
                    (string) $map[$key]['valor_total'],
                    $vProd,
                    PadraoDecimal::SCALE_MONEY,
                );
                $map[$key]['qtd_dets']++;
            }

            $inf = isset($item['inf_ad_prod']) ? trim((string) $item['inf_ad_prod']) : '';
            if ($inf !== '') {
                $map[$key]['inf_ads'][] = $inf;
            }
        }

        $out = [];
        foreach ($map as $row) {
            $qtde = PadraoDecimal::roundHalfUp((string) $row['qtde_pedida'], PadraoDecimal::SCALE_QTY);
            $valorTotal = PadraoDecimal::roundHalfUp((string) $row['valor_total'], PadraoDecimal::SCALE_MONEY);
            $valorUnit = '0';
            if (bccomp($qtde, '0', PadraoDecimal::SCALE_QTY) > 0) {
                $valorUnit = PadraoDecimal::roundHalfUp(
                    bcdiv($valorTotal, $qtde, PadraoDecimal::SCALE_UNIT_PRICE + 4),
                    PadraoDecimal::SCALE_UNIT_PRICE,
                );
            }

            $composicao = $this->composicaoFromInfAds($row['inf_ads'] ?? []);
            $produto = $this->findDepara($empresa, $fornecedor, (string) $row['c_prod']);
            $status = $produto !== null ? 'ok' : 'sem_sku';
            $avisos = [];
            $bloqueio = null;

            if ($produto !== null) {
                $uNf = $this->normUnidade($row['u_com'] ?? null);
                $uSku = $this->normUnidade($produto['unidade_interna'] ?? null);
                $uSkuCom = $this->normUnidade($produto['unidade_comercial'] ?? null);

                // Exact (NxLxC): qLote/qCom é área M² — SKU em M gera "180 M ≠ 1000 M" na conferência.
                if ($composicao !== [] && $uSku === 'M') {
                    $status = 'unidade_incompativel';
                    $bloqueio = sprintf(
                        'SKU %s está em M, mas a NF Exact (%s) é M² (ex.: 1x180x1000). Ajuste o produto para M2/M2 ou troque o de-para.',
                        $produto['codigo'],
                        $row['c_prod'],
                    );
                } elseif ($uNf !== '' && $uSkuCom !== '' && $uNf !== $uSkuCom) {
                    $avisos[] = sprintf(
                        'NF em %s × SKU %s em %s — confira o cadastro antes de receber.',
                        $uNf,
                        $produto['codigo'],
                        $uSkuCom,
                    );
                }

                if ($composicao !== []) {
                    $avisos[] = sprintf(
                        '%s: %d faixa(s) Exact na OC (bobinas L×C) — alinhado à conferência.',
                        $row['c_prod'],
                        count($composicao),
                    );
                }
            }

            $out[] = [
                'c_prod' => $row['c_prod'],
                'x_prod' => $row['x_prod'],
                'ncm' => $row['ncm'],
                'u_com' => $row['u_com'],
                'qtde_pedida' => $qtde,
                'valor_unitario' => $valorUnit,
                'valor_total' => $valorTotal,
                'qtd_dets' => $row['qtd_dets'],
                'composicao' => $composicao,
                'status' => $status,
                'bloqueio' => $bloqueio,
                'avisos' => $avisos,
                'produto_id' => $produto['id'] ?? null,
                'produto_codigo' => $produto['codigo'] ?? null,
                'produto_descricao' => $produto['descricao'] ?? null,
                'produto_unidade_interna' => $produto['unidade_interna'] ?? null,
            ];
        }

        return $out;
    }

    /**
     * @param  list<string>  $infAds
     * @return list<array{largura_mm: string, quantidade: string, comprimento_m: string, ordem: int}>
     */
    private function composicaoFromInfAds(array $infAds): array
    {
        /** @var array<string, array{largura_mm: string, comprimento_m: string, quantidade: string}> $faixas */
        $faixas = [];

        foreach ($infAds as $inf) {
            foreach (NfeExactDimensoes::expandirSlots($inf) as $slot) {
                $key = $slot['largura_mm'].'|'.$slot['comprimento_m'];
                if (! isset($faixas[$key])) {
                    $faixas[$key] = [
                        'largura_mm' => $slot['largura_mm'],
                        'comprimento_m' => $slot['comprimento_m'],
                        'quantidade' => '1',
                    ];
                } else {
                    $faixas[$key]['quantidade'] = (string) ((int) $faixas[$key]['quantidade'] + 1);
                }
            }
        }

        $out = [];
        $ordem = 1;
        foreach ($faixas as $faixa) {
            $out[] = [
                'largura_mm' => $faixa['largura_mm'],
                'quantidade' => $faixa['quantidade'],
                'comprimento_m' => $faixa['comprimento_m'],
                'ordem' => $ordem,
            ];
            $ordem++;
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function temBloqueioUnidade(array $itens): bool
    {
        foreach ($itens as $item) {
            if (($item['status'] ?? '') === 'unidade_incompativel') {
                return true;
            }
        }

        return false;
    }

    private function normUnidade(mixed $raw): string
    {
        $u = strtoupper(trim((string) ($raw ?? '')));
        $u = str_replace(['M²', ' '], ['M2', ''], $u);

        return $u;
    }

    /**
     * @return array{
     *   id: int,
     *   codigo: string,
     *   descricao: ?string,
     *   unidade_comercial: ?string,
     *   unidade_interna: ?string
     * }|null
     */
    private function findDepara(Empresa $empresa, ?Parceiro $fornecedor, string $cProd): ?array
    {
        if ($fornecedor === null) {
            return null;
        }

        $row = ProdutoFornecedorCodigo::query()
            ->with('produto:id,codigo,descricao_comercial,descricao_fiscal,unidade_comercial,unidade_interna')
            ->where('empresa_id', $empresa->id)
            ->where('fornecedor_id', $fornecedor->id)
            ->whereRaw('UPPER(c_prod) = ?', [mb_strtoupper(trim($cProd))])
            ->first();

        if (! $row || ! $row->produto) {
            return null;
        }

        /** @var Produto $produto */
        $produto = $row->produto;

        return [
            'id' => $produto->id,
            'codigo' => $produto->codigo,
            'descricao' => $produto->descricao_comercial ?? $produto->descricao_fiscal,
            'unidade_comercial' => $produto->unidade_comercial,
            'unidade_interna' => $produto->unidade_interna,
        ];
    }

    /**
     * @return array{0: string, 1: ?string} [mod_frete OC, aviso]
     */
    private function resolverModFrete(?string $modXml, bool $temTransportador): array
    {
        if ($modXml === OrdemCompra::MOD_FRETE_CIF || $modXml === null || $modXml === '') {
            return [OrdemCompra::MOD_FRETE_CIF, null];
        }

        if ($modXml === OrdemCompra::MOD_FRETE_FOB) {
            if ($temTransportador) {
                return [OrdemCompra::MOD_FRETE_FOB, null];
            }

            return [
                OrdemCompra::MOD_FRETE_CIF,
                'XML indica FOB, mas transportador não está cadastrado — OC sai como CIF. Cadastre o transportador e ajuste se precisar.',
            ];
        }

        return [
            OrdemCompra::MOD_FRETE_CIF,
            "XML modFrete={$modXml} (fora de CIF/FOB da OC) — sugerido CIF.",
        ];
    }

    private function digits(string $value): string
    {
        return preg_replace('/\D/', '', $value) ?: '';
    }
}
