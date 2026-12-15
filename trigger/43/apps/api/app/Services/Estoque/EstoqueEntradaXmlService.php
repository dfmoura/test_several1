<?php

namespace App\Services\Estoque;

use App\Models\Empresa;
use App\Models\OrdemCompra;
use App\Models\OrdemCompraItem;
use App\Models\Parceiro;
use App\Models\ProdutoFornecedorCodigo;
use App\Services\Fiscal\NfeCompraExtractor;
use App\Services\Fiscal\NfeEntradaService;
use App\Support\BobinaAreaComercial;
use App\Support\NfeExactDimensoes;
use App\Support\OcComposicaoVolumes;
use App\Support\OcReceberConfronto;
use App\Support\PadraoDecimal;
use Illuminate\Http\UploadedFile;
use Illuminate\Validation\ValidationException;

/**
 * Assistência XML na entrada (UC-CPR-004 lean / BL-037).
 * Preview ≠ lançamento — humano confirma e chama EstoqueEntradaService::receber.
 */
class EstoqueEntradaXmlService
{
    public const MAX_FILE_KB = 5120;

    public function __construct(private readonly NfeCompraExtractor $extractor) {}

    /**
     * @return array<string, mixed>
     */
    public function preview(Empresa $empresa, OrdemCompra $oc, UploadedFile $file): array
    {
        $content = (string) file_get_contents($file->getRealPath());

        return $this->previewFromContent($empresa, $oc, $content, 'file');
    }

    /**
     * Preview a partir do XML já em string (upload ou caixa DF-e).
     *
     * @return array<string, mixed>
     */
    public function previewFromContent(
        Empresa $empresa,
        OrdemCompra $oc,
        string $content,
        string $erroCampo = 'file',
    ): array {
        if ($oc->empresa_id !== $empresa->id) {
            abort(404);
        }

        if (! in_array($oc->status, OrdemCompra::STATUSES_RECEBIVEIS, true)) {
            throw ValidationException::withMessages([
                'status' => ['Ordem de compra deve estar ABERTA ou PARCIAL para preview de XML.'],
            ]);
        }

        try {
            $nfe = $this->extractor->extractCompra($content);
        } catch (\InvalidArgumentException $e) {
            throw ValidationException::withMessages([
                $erroCampo => [$e->getMessage()],
            ]);
        }

        if ($nfe['itens'] === []) {
            throw ValidationException::withMessages([
                $erroCampo => ['XML sem itens de produto (det/prod).'],
            ]);
        }

        $oc->load(['itens.produto', 'itens.composicoes', 'fornecedor']);
        /** @var list<array{nivel: string, codigo: string, mensagem: string}> $warnings */
        $warnings = [];

        $emitCnpj = preg_replace('/\D/', '', (string) ($nfe['emit']['cnpj_cpf'] ?? '')) ?? '';
        $fornCnpj = preg_replace('/\D/', '', (string) ($oc->fornecedor?->cnpj_cpf ?? '')) ?? '';
        if ($fornCnpj !== '' && $emitCnpj !== '' && $fornCnpj !== $emitCnpj) {
            $warnings[] = $this->warn(
                'ALERTA',
                'EMIT_FORNECEDOR_DIVERGENTE',
                'CNPJ do emitente no XML difere do fornecedor da OC — confira antes de receber.'
            );
        }
        if ($fornCnpj === '' && $emitCnpj !== '') {
            $warnings[] = $this->warn(
                'ALERTA',
                'FORNECEDOR_SEM_CNPJ',
                'Fornecedor da OC sem CNPJ cadastrado — não foi possível confrontar o emitente.'
            );
        }

        $destCnpj = preg_replace('/\D/', '', (string) ($nfe['dest_cnpj'] ?? '')) ?? '';
        $empCnpj = preg_replace('/\D/', '', (string) ($empresa->cnpj ?? '')) ?? '';
        if ($empCnpj !== '' && $destCnpj !== '' && $empCnpj !== $destCnpj) {
            $outraEmp = Empresa::query()
                ->where('situacao', 'ATIVA')
                ->where('id', '!=', $empresa->id)
                ->get(['id', 'codigo', 'nome_fantasia', 'razao_social', 'cnpj'])
                ->first(function (Empresa $e) use ($destCnpj) {
                    $c = preg_replace('/\D/', '', (string) ($e->cnpj ?? '')) ?? '';

                    return $c !== '' && $c === $destCnpj;
                });

            $msg = 'Destinatário do XML (CNPJ '.$this->maskCnpj($destCnpj).') difere da empresa ativa '
                .($empresa->codigo ? $empresa->codigo.' ' : '')
                .'(CNPJ '.$this->maskCnpj($empCnpj).'). Não lance neste livro.';
            if ($outraEmp) {
                $label = $outraEmp->codigo
                    .($outraEmp->nome_fantasia ? ' — '.$outraEmp->nome_fantasia : '');
                $msg .= ' Troque para a EMP '.$label.' (mesmo CNPJ do destinatário) e abra a OC nela.';
            } else {
                $msg .= ' Se o CNPJ não é desta instalação, a NF não deve entrar aqui.';
            }
            $warnings[] = $this->warn('ALERTA', 'DEST_CNPJ_DIVERGENTE', $msg);
        }

        $maps = ProdutoFornecedorCodigo::query()
            ->where('empresa_id', $empresa->id)
            ->where('fornecedor_id', $oc->fornecedor_id)
            ->get()
            ->keyBy('c_prod');

        $pendentes = $oc->itens
            ->filter(function (OrdemCompraItem $item) {
                $rest = bcsub((string) $item->qtde_pedida, (string) $item->qtde_recebida, PadraoDecimal::SCALE_QTY);

                return bccomp($rest, '0', PadraoDecimal::SCALE_QTY) > 0;
            })
            ->values();

        $usedOcItemIds = [];
        $linhas = [];
        // OC de reposição consolidada (1 SKU): N dets da NF → 1 linha OC, mesmo sem de-para.
        $unicoPendente = $pendentes->count() === 1;

        foreach ($nfe['itens'] as $xmlItem) {
            $match = $this->sugerirMatch($xmlItem, $pendentes, $maps, $usedOcItemIds);
            // N→1: de-para cProd (Exact) OU OC com um único item pendente (a repor consolidado).
            // Demais estratégias (qtde/NCM com vários pendentes) continuam 1:1 via usedOcItemIds.
            $agregaNpara1 = ($match['motivo'] ?? '') === 'de-para cProd'
                || ($unicoPendente && $match['ordem_compra_item_id'] !== null);
            if ($match['ordem_compra_item_id'] !== null && ! $agregaNpara1) {
                $usedOcItemIds[] = $match['ordem_compra_item_id'];
            }

            $linhas[] = [
                'n_item' => $xmlItem['n_item'],
                'c_prod' => $xmlItem['c_prod'],
                'x_prod' => $xmlItem['x_prod'],
                'ncm' => $xmlItem['ncm'],
                'u_com' => $xmlItem['u_com'],
                'q_com' => $xmlItem['q_com'],
                'v_un_com' => $xmlItem['v_un_com'],
                'v_prod' => $xmlItem['v_prod'],
                'cfop' => $xmlItem['cfop'],
                'orig' => $xmlItem['orig'] ?? null,
                'cst_icms' => $xmlItem['cst_icms'] ?? null,
                'csosn' => $xmlItem['csosn'] ?? null,
                'v_bc' => $xmlItem['v_bc'] ?? null,
                'p_icms' => $xmlItem['p_icms'] ?? null,
                'v_icms' => $xmlItem['v_icms'] ?? null,
                'cst_ipi' => $xmlItem['cst_ipi'] ?? null,
                'p_ipi' => $xmlItem['p_ipi'] ?? null,
                'v_ipi' => $xmlItem['v_ipi'] ?? null,
                'v_pis' => $xmlItem['v_pis'] ?? null,
                'v_cofins' => $xmlItem['v_cofins'] ?? null,
                'cst_ibs_cbs' => $xmlItem['cst_ibs_cbs'] ?? null,
                'c_class_trib' => $xmlItem['c_class_trib'] ?? null,
                'v_bc_ibs_cbs' => $xmlItem['v_bc_ibs_cbs'] ?? null,
                'v_ibs' => $xmlItem['v_ibs'] ?? null,
                'v_cbs' => $xmlItem['v_cbs'] ?? null,
                'p_cbs' => $xmlItem['p_cbs'] ?? null,
                'p_ibs_uf' => $xmlItem['p_ibs_uf'] ?? null,
                'v_ibs_uf' => $xmlItem['v_ibs_uf'] ?? null,
                'p_ibs_mun' => $xmlItem['p_ibs_mun'] ?? null,
                'v_ibs_mun' => $xmlItem['v_ibs_mun'] ?? null,
                'x_ped' => $xmlItem['x_ped'] ?? null,
                'n_item_ped' => $xmlItem['n_item_ped'] ?? null,
                'n_fci' => $xmlItem['n_fci'] ?? null,
                'inf_ad_prod' => $xmlItem['inf_ad_prod'] ?? null,
                'rastros' => $xmlItem['rastros'] ?? [],
                'match' => $match,
            ];
        }

        $sugeridosReceber = [];
        foreach ($linhas as $linha) {
            $ocItemId = $linha['match']['ordem_compra_item_id'] ?? null;
            if ($ocItemId === null) {
                continue;
            }
            if (! isset($sugeridosReceber[$ocItemId])) {
                $sugeridosReceber[$ocItemId] = '0';
            }
            $sugeridosReceber[$ocItemId] = PadraoDecimal::roundHalfUp(
                bcadd($sugeridosReceber[$ocItemId], (string) $linha['q_com'], PadraoDecimal::SCALE_QTY + 4),
                PadraoDecimal::SCALE_QTY
            );
        }

        $itensReceber = [];
        $valorItensSugerido = '0';
        $detsPorOc = [];
        foreach ($linhas as $linha) {
            $ocItemId = $linha['match']['ordem_compra_item_id'] ?? null;
            if ($ocItemId === null) {
                continue;
            }
            $detsPorOc[(int) $ocItemId] = ($detsPorOc[(int) $ocItemId] ?? 0) + 1;
        }
        foreach ($sugeridosReceber as $ocItemId => $qtde) {
            $ocItem = $pendentes->firstWhere('id', (int) $ocItemId);
            $rastros = $this->rastrosDaOc($linhas, (int) $ocItemId);
            $itemSug = [
                'ordem_compra_item_id' => (int) $ocItemId,
                'qtde_recebida' => $qtde,
            ];
            $nDets = $detsPorOc[(int) $ocItemId] ?? 0;
            if ($nDets > 1) {
                $warnings[] = $this->warn(
                    'INFO',
                    'MULTI_DET_AGREGADO',
                    'Item OC #'.$ocItemId.': '.$nDets.' itens da NF somam '.$qtde
                    .' (un. comercial) nesta linha — bobinas/volumes ficam abaixo, não como linhas da OC.'
                );
            }
            if ($ocItem?->produto?->controla_lote && $rastros !== []) {
                $dataEntrada = $nfe['data_emissao'] ?? now()->toDateString();
                $lotes = [];
                $fonteInfAd = false;
                foreach ($rastros as $rastro) {
                    if (($rastro['fonte'] ?? 'rastro') === 'inf_ad_prod') {
                        $fonteInfAd = true;
                    }
                    $lotes[] = [
                        'codigo' => $rastro['codigo'],
                        'qtde' => $rastro['qtde'],
                        'data_entrada' => $dataEntrada,
                        'data_fabricacao' => $rastro['data_fabricacao'],
                        'data_validade' => $rastro['data_validade'],
                        'largura_mm' => $rastro['largura_mm'] ?? null,
                        'comprimento_m' => $rastro['comprimento_m'] ?? null,
                    ];
                }
                $itemSug['lotes'] = $lotes;
                // Compat legado (UI antiga / 1 volume):
                $itemSug['lote_codigo'] = $lotes[0]['codigo'];
                $itemSug['lote_data_fabricacao'] = $lotes[0]['data_fabricacao'];
                $itemSug['lote_data_validade'] = $lotes[0]['data_validade'];
                $itemSug['lote_data_entrada'] = $dataEntrada;
                if ($fonteInfAd) {
                    $warnings[] = $this->warn(
                        'INFO',
                        'LOTE_INF_AD_PROD',
                        'Item OC #'.$ocItemId.': lote sugerido a partir da informação adicional do produto (infAdProd/xProd) — confira o código e a quantidade.'
                    );
                }
                if (count($lotes) > 1) {
                    $warnings[] = $this->warn(
                        'INFO',
                        'MULTI_VOLUME',
                        'Item OC #'.$ocItemId.': '.count($lotes).' volumes (rastros) sugeridos — confira dimensões e confirme.'
                    );
                }
                if (NfeExactDimensoes::algumSemDimensao($lotes)) {
                    $warnings[] = $this->warn(
                        'ALERTA',
                        'DIMENSAO_VOLUME_INCOMPLETA',
                        'Item OC #'.$ocItemId.': um ou mais volumes sem largura×comprimento sugeridos — informe na conferência.'
                    );
                }
            } elseif ($ocItem?->produto?->controla_lote
                && $ocItem->relationLoaded('composicoes')
                && $ocItem->composicoes->isNotEmpty()) {
                // Fallback: NF sem rastro → detalhe do pedido (composição OC).
                $dataEntrada = $nfe['data_emissao'] ?? now()->toDateString();
                $lotes = OcComposicaoVolumes::expandir(
                    $ocItem->composicoes,
                    $dataEntrada,
                    $oc->codigo,
                    (int) $ocItem->ordem,
                    $ocItem->produto,
                );
                if ($lotes !== []) {
                    $itemSug['lotes'] = $lotes;
                    $itemSug['lote_codigo'] = $lotes[0]['codigo'] !== '' ? $lotes[0]['codigo'] : null;
                    $itemSug['lote_data_entrada'] = $dataEntrada;
                    $warnings[] = $this->warn(
                        'INFO',
                        'VOLUME_OC_COMPOSICAO',
                        'Item OC #'.$ocItemId.': '.count($lotes)
                        .' volume(s) do detalhe do pedido (sem rastro na NF). '
                        .'nLote INT-… é interno provisório — troque se tiver o lote do fornecedor.'
                    );
                    $somaArea = OcComposicaoVolumes::somaAreaM2($ocItem->composicoes);
                    $somaCom = BobinaAreaComercial::fromAreaM2($ocItem->produto, $somaArea);
                    if (bccomp($somaCom, $qtde, PadraoDecimal::SCALE_QTY) !== 0) {
                        $warnings[] = $this->warn(
                            'ALERTA',
                            'COMPOSICAO_VS_QCOM',
                            'Item OC #'.$ocItemId.': detalhe do pedido ('.$somaCom
                            .' un. comercial / '.$somaArea.' m²) difere da qtde da NF/linha ('.$qtde
                            .') — ajuste volumes na conferência.'
                        );
                    }
                }
            }
            $itensReceber[] = $itemSug;
            if ($ocItem) {
                $linhaValor = PadraoDecimal::roundHalfUp(
                    bcmul($qtde, (string) $ocItem->valor_unitario, PadraoDecimal::SCALE_UNIT_PRICE + 4),
                    PadraoDecimal::SCALE_MONEY
                );
                $valorItensSugerido = bcadd($valorItensSugerido, $linhaValor, PadraoDecimal::SCALE_MONEY);
            }
        }
        $valorItensSugerido = PadraoDecimal::roundHalfUp($valorItensSugerido, PadraoDecimal::SCALE_MONEY);

        $confrontoVolumes = OcReceberConfronto::montar($pendentes, $linhas);
        foreach ($confrontoVolumes as $cf) {
            if (! ($cf['divergente'] ?? false)) {
                continue;
            }
            $msg = implode(' ', $cf['mensagens'] ?? []);
            if ($msg === '') {
                continue;
            }
            $warnings[] = $this->warn(
                'ALERTA',
                'PEDIDO_VS_NF_VOLUMES',
                'Item OC #'.$cf['ordem_compra_item_id'].' ('.($cf['produto_codigo'] ?? '?').'): '.$msg
                .' Confira o bloco Confronto antes de receber.'
            );
        }

        $parcelas = $nfe['parcelas'] ?? [];
        $somaParcelas = '0';
        foreach ($parcelas as $p) {
            $somaParcelas = bcadd($somaParcelas, (string) $p['valor'], PadraoDecimal::SCALE_MONEY);
        }
        $somaParcelas = PadraoDecimal::roundHalfUp($somaParcelas, PadraoDecimal::SCALE_MONEY);

        $totais = $nfe['totais'] ?? [];
        $valorNf = $nfe['valor_nf'] ?? ($totais['v_nf'] ?? null);
        if ($parcelas !== [] && $valorNf !== null && bccomp($somaParcelas, (string) $valorNf, PadraoDecimal::SCALE_MONEY) !== 0) {
            $warnings[] = $this->warn(
                'ALERTA',
                'PARCELAS_VS_VNF',
                "Soma das parcelas (R$ {$somaParcelas}) difere do vNF (R$ {$valorNf}) — confira antes de confirmar."
            );
        }
        if ($parcelas !== [] && bccomp($valorItensSugerido, '0', PadraoDecimal::SCALE_MONEY) > 0
            && bccomp($somaParcelas, $valorItensSugerido, PadraoDecimal::SCALE_MONEY) !== 0) {
            $diff = PadraoDecimal::roundHalfUp(
                bcsub($somaParcelas, $valorItensSugerido, PadraoDecimal::SCALE_MONEY + 2),
                PadraoDecimal::SCALE_MONEY
            );
            $explicacao = $this->explicarDiffFiscal($diff, $totais);
            if ($explicacao !== null) {
                $warnings[] = $this->warn(
                    'INFO',
                    'PARCELAS_VS_OC_FISCAL_OK',
                    "Pagar R$ {$somaParcelas} (parcelas/vNF) × estoque R$ {$valorItensSugerido} (OC). "
                    ."Diferença R$ {$diff} explicada por {$explicacao}. "
                    .'Mantenha as parcelas da NF no financeiro; o MOV segue o valor da OC.'
                );
            } else {
                $warnings[] = $this->warn(
                    'ALERTA',
                    'PARCELAS_VS_OC',
                    "A pagar (parcelas da NF: R$ {$somaParcelas}) difere do valor mercadoria da OC (R$ {$valorItensSugerido}). "
                    .'Esperado quando a NF cobra o pedido e o físico veio a menos: títulos seguem as parcelas; '
                    .'estoque só a quantidade conferida. Confira só se houver preço/frete/ST não mapeado.'
                );
            }
        }

        return [
            'nf' => [
                'chave' => $nfe['chave_nfe'],
                'numero' => $nfe['numero'],
                'serie' => $nfe['serie'],
                'data_emissao' => $nfe['data_emissao'],
                'vencimento_sugerido' => $nfe['vencimento_sugerido'],
                'valor_nf' => $nfe['valor_nf'],
                'totais' => $nfe['totais'] ?? null,
                'parcelas' => $parcelas,
                'destinatario' => [
                    'cnpj_cpf' => $nfe['dest_cnpj'] ?? $nfe['dest_cpf'] ?? null,
                    'ie' => $nfe['dest_ie'] ?? null,
                    'uf' => $nfe['dest_uf'] ?? null,
                ],
                'emitente' => [
                    'cnpj_cpf' => $nfe['emit']['cnpj_cpf'] ?? null,
                    'razao_social' => $nfe['emit']['razao_social'] ?? null,
                    'nome_fantasia' => $nfe['emit']['nome_fantasia'] ?? null,
                    'ie' => $nfe['emit']['ie'] ?? null,
                    'uf' => $nfe['emit']['uf'] ?? null,
                    'crt' => $nfe['emit']['crt'] ?? null,
                ],
                'nat_op' => $nfe['nat_op'] ?? null,
                'id_dest' => $nfe['id_dest'] ?? null,
                'modelo' => $nfe['modelo'] ?? null,
            ],
            'espelho' => $this->montarEspelho($nfe, $linhas),
            'warnings' => $warnings,
            'linhas' => $linhas,
            'confronto_volumes' => $confrontoVolumes,
            'sugerido_receber' => [
                'nf_chave' => $nfe['chave_nfe'],
                'nf_numero' => $nfe['numero'],
                'nf_data' => $nfe['data_emissao'],
                'nf_valor' => $nfe['valor_nf'],
                'nf_totais' => $nfe['totais'] ?? null,
                'vencimento' => $nfe['vencimento_sugerido'],
                'parcelas' => $parcelas,
                'itens' => $itensReceber,
            ],
            'oc_itens' => $pendentes->map(fn (OrdemCompraItem $item) => [
                'id' => $item->id,
                'produto_id' => $item->produto_id,
                'produto' => $item->produto ? [
                    'id' => $item->produto->id,
                    'codigo' => $item->produto->codigo,
                    'descricao_fiscal' => $item->produto->descricao_fiscal,
                    'ncm' => $item->produto->ncm,
                    'unidade_comercial' => $item->produto->unidade_comercial,
                ] : null,
                'qtde_pedida' => (string) $item->qtde_pedida,
                'qtde_recebida' => (string) $item->qtde_recebida,
                'qtde_pendente' => PadraoDecimal::roundHalfUp(
                    bcsub((string) $item->qtde_pedida, (string) $item->qtde_recebida, PadraoDecimal::SCALE_QTY + 4),
                    PadraoDecimal::SCALE_QTY
                ),
                'unidade' => $item->unidade,
            ])->values()->all(),
        ];
    }

    /**
     * Persiste de-para cProd após receber (humano confirmou o vínculo).
     *
     * @param  list<array{c_prod: string, produto_id: int, x_prod?: ?string}>  $maps
     */
    public function persistMaps(Empresa $empresa, Parceiro|int $fornecedor, array $maps): void
    {
        $fornecedorId = $fornecedor instanceof Parceiro ? $fornecedor->id : $fornecedor;

        foreach ($maps as $row) {
            $cProd = trim((string) ($row['c_prod'] ?? ''));
            $produtoId = (int) ($row['produto_id'] ?? 0);
            if ($cProd === '' || $produtoId <= 0) {
                continue;
            }

            ProdutoFornecedorCodigo::query()->updateOrCreate(
                [
                    'empresa_id' => $empresa->id,
                    'fornecedor_id' => $fornecedorId,
                    'c_prod' => $cProd,
                ],
                [
                    'produto_id' => $produtoId,
                    'x_prod' => isset($row['x_prod']) ? $this->nullIfEmpty($row['x_prod']) : null,
                ]
            );
        }
    }

    /**
     * @param  array<string, mixed>  $xmlItem
     * @param  \Illuminate\Support\Collection<int, OrdemCompraItem>  $pendentes
     * @param  \Illuminate\Support\Collection<string, ProdutoFornecedorCodigo>  $maps
     * @param  list<int>  $usedOcItemIds
     * @return array{ordem_compra_item_id: ?int, produto_id: ?int, confianca: string, motivo: string}
     */
    private function sugerirMatch($xmlItem, $pendentes, $maps, array $usedOcItemIds): array
    {
        $cProd = (string) $xmlItem['c_prod'];

        // 1) De-para explícito — reutiliza o mesmo item OC (vários det Exact → 1 SKU)
        $map = $maps->get($cProd);
        if ($map) {
            $item = $pendentes->first(
                fn (OrdemCompraItem $i) => $i->produto_id === $map->produto_id
            );
            if ($item) {
                return [
                    'ordem_compra_item_id' => $item->id,
                    'produto_id' => $item->produto_id,
                    'confianca' => 'ALTA',
                    'motivo' => 'de-para cProd',
                ];
            }
        }

        // 2) Único item OC pendente com mesma qtde comercial
        $qCom = PadraoDecimal::roundHalfUp((string) $xmlItem['q_com'], PadraoDecimal::SCALE_QTY);
        $byQty = $pendentes->filter(function (OrdemCompraItem $i) use ($qCom, $usedOcItemIds) {
            if (in_array($i->id, $usedOcItemIds, true)) {
                return false;
            }
            $pend = PadraoDecimal::roundHalfUp(
                bcsub((string) $i->qtde_pedida, (string) $i->qtde_recebida, PadraoDecimal::SCALE_QTY + 4),
                PadraoDecimal::SCALE_QTY
            );

            return bccomp($pend, $qCom, PadraoDecimal::SCALE_QTY) === 0;
        });
        if ($byQty->count() === 1) {
            /** @var OrdemCompraItem $item */
            $item = $byQty->first();

            return [
                'ordem_compra_item_id' => $item->id,
                'produto_id' => $item->produto_id,
                'confianca' => 'MEDIA',
                'motivo' => 'quantidade pendente igual',
            ];
        }

        // 3) NCM único entre pendentes
        $ncm = $xmlItem['ncm'] ?? null;
        if ($ncm) {
            $byNcm = $pendentes->filter(function (OrdemCompraItem $i) use ($ncm, $usedOcItemIds) {
                if (in_array($i->id, $usedOcItemIds, true)) {
                    return false;
                }
                $prodNcm = preg_replace('/\D/', '', (string) ($i->produto?->ncm ?? '')) ?? '';

                return $prodNcm !== '' && $prodNcm === $ncm;
            });
            if ($byNcm->count() === 1) {
                /** @var OrdemCompraItem $item */
                $item = $byNcm->first();

                return [
                    'ordem_compra_item_id' => $item->id,
                    'produto_id' => $item->produto_id,
                    'confianca' => 'BAIXA',
                    'motivo' => 'NCM único na OC',
                ];
            }
        }

        // 4) Único pendente restante
        $rest = $pendentes->filter(fn (OrdemCompraItem $i) => ! in_array($i->id, $usedOcItemIds, true));
        if ($rest->count() === 1) {
            /** @var OrdemCompraItem $item */
            $item = $rest->first();

            return [
                'ordem_compra_item_id' => $item->id,
                'produto_id' => $item->produto_id,
                'confianca' => 'BAIXA',
                'motivo' => 'único item pendente na OC',
            ];
        }

        return [
            'ordem_compra_item_id' => null,
            'produto_id' => null,
            'confianca' => 'NENHUMA',
            'motivo' => 'selecione o item da OC',
        ];
    }

    /**
     * Espelho só leitura — matéria-prima do livro, não escrituração.
     *
     * @param  array<string, mixed>  $nfe
     * @param  list<array<string, mixed>>  $linhas
     * @return array<string, mixed>
     */
    private function montarEspelho(array $nfe, array $linhas): array
    {
        $totais = $nfe['totais'] ?? [];

        return [
            'nat_op' => $nfe['nat_op'] ?? null,
            'id_dest' => $nfe['id_dest'] ?? null,
            'modelo' => $nfe['modelo'] ?? null,
            'serie' => $nfe['serie'] ?? null,
            'numero' => $nfe['numero'] ?? null,
            'emit_uf' => $nfe['emit']['uf'] ?? null,
            'emit_crt' => $nfe['emit']['crt'] ?? null,
            'totais' => [
                'v_bc' => $totais['v_bc'] ?? null,
                'v_icms' => $totais['v_icms'] ?? null,
                'v_ipi' => $totais['v_ipi'] ?? null,
                'v_pis' => $totais['v_pis'] ?? null,
                'v_cofins' => $totais['v_cofins'] ?? null,
                'v_st' => $totais['v_st'] ?? null,
                'v_nf' => $totais['v_nf'] ?? $nfe['valor_nf'] ?? null,
                'v_bc_ibs_cbs' => $totais['v_bc_ibs_cbs'] ?? null,
                'v_ibs' => $totais['v_ibs'] ?? null,
                'v_cbs' => $totais['v_cbs'] ?? null,
                'v_ibs_uf' => $totais['v_ibs_uf'] ?? null,
                'v_ibs_mun' => $totais['v_ibs_mun'] ?? null,
            ],
            'complementos' => NfeEntradaService::montarComplementos($nfe),
            'itens' => array_map(static function (array $linha): array {
                return [
                    'n_item' => $linha['n_item'],
                    'c_prod' => $linha['c_prod'] ?? null,
                    'x_prod' => $linha['x_prod'] ?? null,
                    'cfop' => $linha['cfop'] ?? null,
                    'ncm' => $linha['ncm'] ?? null,
                    'orig' => $linha['orig'] ?? null,
                    'cst' => $linha['cst_icms'] ?? $linha['csosn'] ?? null,
                    'v_bc' => $linha['v_bc'] ?? null,
                    'p_icms' => $linha['p_icms'] ?? null,
                    'v_icms' => $linha['v_icms'] ?? null,
                    'cst_ipi' => $linha['cst_ipi'] ?? null,
                    'p_ipi' => $linha['p_ipi'] ?? null,
                    'v_ipi' => $linha['v_ipi'] ?? null,
                    'v_pis' => $linha['v_pis'] ?? null,
                    'v_cofins' => $linha['v_cofins'] ?? null,
                    'v_prod' => $linha['v_prod'] ?? null,
                    'cst_ibs_cbs' => $linha['cst_ibs_cbs'] ?? null,
                    'c_class_trib' => $linha['c_class_trib'] ?? null,
                    'v_bc_ibs_cbs' => $linha['v_bc_ibs_cbs'] ?? null,
                    'v_ibs' => $linha['v_ibs'] ?? null,
                    'v_cbs' => $linha['v_cbs'] ?? null,
                    'p_cbs' => $linha['p_cbs'] ?? null,
                    'x_ped' => $linha['x_ped'] ?? null,
                    'n_item_ped' => $linha['n_item_ped'] ?? null,
                    'n_fci' => $linha['n_fci'] ?? null,
                    'inf_ad_prod' => $linha['inf_ad_prod'] ?? null,
                ];
            }, $linhas),
        ];
    }

    private function nullIfEmpty(mixed $value): mixed
    {
        if ($value === null) {
            return null;
        }
        if (is_string($value) && trim($value) === '') {
            return null;
        }

        return $value;
    }

    /**
     * Volumes sugeridos a partir das linhas XML amarradas ao item da OC (F2 / F2.1).
     *
     * Cada ocorrência de rastro (ou cada det com rastro) vira um volume — mesmo
     * nLote em bobinas distintas NÃO se funde (etiqueta/QR por volume físico).
     * Dentro do mesmo det, rastros idênticos ainda acumulam.
     * Dimensão: slots Exact em infAdProd (NxLxC) amarrados por área (= qLote).
     *
     * @param  list<array<string, mixed>>  $linhas
     * @return list<array{codigo: string, qtde: string, data_fabricacao: ?string, data_validade: ?string, fonte?: string, largura_mm?: ?string, comprimento_m?: ?string}>
     */
    private function rastrosDaOc(array $linhas, int $ocItemId): array
    {
        $out = [];

        foreach ($linhas as $linha) {
            if ((int) ($linha['match']['ordem_compra_item_id'] ?? 0) !== $ocItemId) {
                continue;
            }
            $rastros = $linha['rastros'] ?? [];
            if (! is_array($rastros) || $rastros === []) {
                continue;
            }

            // Dentro do mesmo det: acumula nLote repetido; entre dets: 1 volume cada.
            $seenNoDet = [];
            $volumesDet = [];
            foreach ($rastros as $rastro) {
                if (! is_array($rastro)) {
                    continue;
                }
                $codigo = trim((string) ($rastro['codigo'] ?? ''));
                if ($codigo === '') {
                    continue;
                }
                $qtdeRastro = (string) ($rastro['qtde'] ?? '0');
                if (bccomp($qtdeRastro, '0', PadraoDecimal::SCALE_QTY) <= 0) {
                    $qtdeRastro = (string) ($linha['q_com'] ?? '0');
                }
                if (isset($seenNoDet[$codigo])) {
                    $idx = $seenNoDet[$codigo];
                    $volumesDet[$idx]['qtde'] = PadraoDecimal::roundHalfUp(
                        bcadd((string) $volumesDet[$idx]['qtde'], $qtdeRastro, PadraoDecimal::SCALE_QTY + 4),
                        PadraoDecimal::SCALE_QTY
                    );

                    continue;
                }
                $seenNoDet[$codigo] = count($volumesDet);
                $volumesDet[] = [
                    'codigo' => $codigo,
                    'qtde' => PadraoDecimal::roundHalfUp($qtdeRastro, PadraoDecimal::SCALE_QTY),
                    'data_fabricacao' => $rastro['data_fabricacao'] ?? null,
                    'data_validade' => $rastro['data_validade'] ?? null,
                    'fonte' => (string) ($rastro['fonte'] ?? 'rastro'),
                    'largura_mm' => null,
                    'comprimento_m' => null,
                ];
            }

            $volumesDet = NfeExactDimensoes::amarrarVolumes(
                $volumesDet,
                is_string($linha['inf_ad_prod'] ?? null) ? $linha['inf_ad_prod'] : null,
                is_string($linha['x_prod'] ?? null) ? $linha['x_prod'] : null,
                is_string($linha['c_prod'] ?? null) ? $linha['c_prod'] : null,
            );

            foreach ($volumesDet as $vol) {
                $out[] = $vol;
            }
        }

        return $out;
    }

    /**
     * @deprecated use rastrosDaOc — mantido só para leitura histórica
     *
     * @param  list<array<string, mixed>>  $linhas
     * @return array{codigo: string, qtde: string, data_fabricacao: ?string, data_validade: ?string}|null
     */
    private function primeiroRastroDaOc(array $linhas, int $ocItemId): ?array
    {
        $all = $this->rastrosDaOc($linhas, $ocItemId);

        return $all[0] ?? null;
    }

    /**
     * @return array{nivel: string, codigo: string, mensagem: string}
     */
    private function warn(string $nivel, string $codigo, string $mensagem): array
    {
        return [
            'nivel' => $nivel,
            'codigo' => $codigo,
            'mensagem' => $mensagem,
        ];
    }

    /**
     * @param  array<string, mixed>  $totais
     */
    private function explicarDiffFiscal(string $diff, array $totais): ?string
    {
        $abs = bccomp($diff, '0', PadraoDecimal::SCALE_MONEY) < 0
            ? PadraoDecimal::roundHalfUp(bcmul($diff, '-1', PadraoDecimal::SCALE_MONEY + 2), PadraoDecimal::SCALE_MONEY)
            : $diff;

        $candidatos = [];
        foreach (['v_ipi' => 'IPI', 'v_frete' => 'frete', 'v_outro' => 'outras despesas', 'v_st' => 'ICMS-ST'] as $key => $label) {
            $v = isset($totais[$key]) && $totais[$key] !== null && $totais[$key] !== ''
                ? PadraoDecimal::roundHalfUp((string) $totais[$key], PadraoDecimal::SCALE_MONEY)
                : '0.00';
            if (bccomp($v, '0', PadraoDecimal::SCALE_MONEY) > 0) {
                $candidatos[] = ['valor' => $v, 'label' => $label];
            }
        }

        foreach ($candidatos as $c) {
            if (bccomp($abs, $c['valor'], PadraoDecimal::SCALE_MONEY) === 0) {
                return $c['label'].' da NF (R$ '.$c['valor'].')';
            }
        }

        // Combinações comuns: IPI+frete, IPI+outro
        $n = count($candidatos);
        for ($i = 0; $i < $n; $i++) {
            for ($j = $i + 1; $j < $n; $j++) {
                $soma = PadraoDecimal::roundHalfUp(
                    bcadd($candidatos[$i]['valor'], $candidatos[$j]['valor'], PadraoDecimal::SCALE_MONEY + 2),
                    PadraoDecimal::SCALE_MONEY
                );
                if (bccomp($abs, $soma, PadraoDecimal::SCALE_MONEY) === 0) {
                    return $candidatos[$i]['label'].' + '.$candidatos[$j]['label']
                        .' (R$ '.$soma.')';
                }
            }
        }

        return null;
    }

    private function maskCnpj(string $digits): string
    {
        $d = preg_replace('/\D/', '', $digits) ?? '';
        if (strlen($d) !== 14) {
            return $d;
        }

        return substr($d, 0, 2).'.'.substr($d, 2, 3).'.'.substr($d, 5, 3).'/'
            .substr($d, 8, 4).'-'.substr($d, 12, 2);
    }
}
