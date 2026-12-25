<?php

namespace App\Services\Fiscal;

use App\Models\Empresa;
use App\Models\Faturamento;
use App\Models\FaturamentoItem;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\Produto;
use App\Services\Cadastros\ParceiroFiscalRules;
use App\Services\Producao\PaEmbalagemService;
use App\Support\PadraoDecimal;

/**
 * Monta o JSON Focus (NF-e / NFS-e Nacional) a partir do FAT.
 * `_meta` fica só na cópia persistida — o HTTP envia o payload limpo.
 *
 * @see ../28/docs/FOCUS_NFE_MAPEAMENTO.md
 */
class FocusPayloadBuilder
{
    public function __construct(
        private readonly PaEmbalagemService $embalagem,
        private readonly FiscalSaidaTransporte $transporte,
        private readonly NfePaQtdeModalidade $qtdeModo,
        private readonly NfeCobrancaSaida $cobranca,
    ) {}

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return array{payload: array<string, mixed>, http: array<string, mixed>}
     */
    public function nfe(Empresa $empresa, Parceiro $dest, Faturamento $fat, array $itens, string $ref): array
    {
        $ufEmp = strtoupper(trim((string) $empresa->uf));
        $ufDest = strtoupper(trim((string) $dest->uf));
        $familia = (string) ($itens[0]['familia_fiscal'] ?? 'PA-ETQ');
        $doc = preg_replace('/\D/', '', (string) $dest->cnpj_cpf) ?: '';
        $ie = ParceiroFiscalRules::normalizeIe($dest->ie);
        $ind = (int) ($dest->ind_ie_dest ?: ParceiroFiscalRules::deriveIndIeDest($ie));
        $itens = ItensFiscaisNfe::aplicarDescontoDocumento(
            $itens,
            PadraoDecimal::roundHalfUp((string) ($fat->valor_desconto ?? '0'), PadraoDecimal::SCALE_MONEY)
        );
        $valorProdutos = $this->soma($itens);
        $valorDesc = $this->somaDesconto($itens);
        $valor = PadraoDecimal::roundHalfUp(
            bcsub((string) $valorProdutos, (string) $valorDesc, PadraoDecimal::SCALE_MONEY + 2),
            PadraoDecimal::SCALE_MONEY
        );
        $emissao = now()->timezone('America/Sao_Paulo')->format('Y-m-d\TH:i:sP');

        $pedido = $fat->pedido_id
            ? ($fat->pedido ?? Pedido::query()->findOrFail((int) $fat->pedido_id))
            : null;
        if ($pedido instanceof Pedido) {
            $fat->setRelation('pedido', $pedido);
        }
        $embs = $pedido
            ? $this->embalagem->confirmadasDoPedido($empresa, $pedido)
            : collect();
        $volTransp = $pedido
            ? $this->embalagem->volumesTransportePedido($empresa, $pedido)
            : null;
        $modoQtde = $this->qtdeModo->efetivo($fat, $empresa, $pedido);

        $fat->loadMissing('transportador');
        $modFrete = $this->modalidadeFreteDoFat($fat);
        $transpFocus = $this->transporte->focusTransportador($fat->transportador);
        $enderecoDest = $this->enderecoDestinatario($dest, $ufDest);

        $mapped = [];
        $n = 0;
        foreach ($itens as $linha) {
            $n++;
            $aplicado = $this->qtdeModo->aplicarItem($linha, $embs, $modoQtde);
            $linha = $aplicado['linha'];
            $embTexto = $aplicado['inf_ad'];
            $produto = $this->produtoDaLinha($linha);
            $qtde = (float) PadraoDecimal::roundHalfUp((string) $linha['qtde'], PadraoDecimal::SCALE_QTY);
            $unit = (float) PadraoDecimal::roundHalfUp((string) $linha['preco_unitario'], PadraoDecimal::SCALE_NF_UNIT);
            $bruto = (float) PadraoDecimal::roundHalfUp((string) $linha['valor'], PadraoDecimal::SCALE_MONEY);
            $descItem = (float) PadraoDecimal::roundHalfUp(
                (string) ($linha['valor_desconto'] ?? '0'),
                PadraoDecimal::SCALE_MONEY
            );
            $un = strtoupper(trim((string) ($linha['unidade'] ?: $produto?->unidade_comercial ?: 'UN')));
            $cfop = FiscalSaidaDefaults::cfopSaida(
                (string) ($linha['familia_fiscal'] ?? $familia),
                $ufEmp,
                $ufDest,
                $produto?->cfop_saida_padrao,
                (int) ($empresa->crt ?? 1),
            );
            $item = [
                'numero_item' => $n,
                'codigo_produto' => $produto?->codigo ?: 'FAT'.$n,
                'descricao' => NfeItemTexto::xProd(
                    $produto?->descricao_fiscal,
                    (string) ($linha['descricao_pedido'] ?? $linha['descricao'] ?? ''),
                    $produto?->codigo
                ),
                'codigo_ncm' => $this->ncm($produto),
                'cfop' => $cfop,
                'unidade_comercial' => $un,
                'quantidade_comercial' => $qtde,
                'valor_unitario_comercial' => $unit,
                'valor_bruto' => $bruto,
                'unidade_tributavel' => $un,
                'quantidade_tributavel' => $qtde,
                'valor_unitario_tributavel' => $unit,
                'icms_origem' => (int) ($produto?->origem ?? 0),
                'icms_situacao_tributaria' => $produto?->csosn ?: FiscalSaidaDefaults::CSOSN_SIMPLES,
                'pis_situacao_tributaria' => $produto?->cst_pis ?: FiscalSaidaDefaults::CST_PIS,
                'cofins_situacao_tributaria' => $produto?->cst_cofins ?: FiscalSaidaDefaults::CST_COFINS,
            ];
            if ($descItem > 0) {
                $item['valor_desconto'] = $descItem;
            }
            if ($embTexto) {
                $item['informacoes_adicionais_produto'] = mb_substr($embTexto, 0, 500);
            }
            $cest = preg_replace('/\D/', '', (string) ($produto?->cest ?? '')) ?: '';
            if ($cest !== '') {
                $item['codigo_cest'] = $cest;
            }
            $ean = preg_replace('/\D/', '', (string) ($produto?->gtin ?? '')) ?: '';
            if ($ean !== '') {
                $item['codigo_barras_comercial'] = $ean;
            }
            $mapped[] = $item;
        }

        $familiasNat = [];
        foreach ($itens as $linhaNat) {
            $familiasNat[] = (string) ($linhaNat['familia_fiscal'] ?? $familia);
        }
        $payload = $this->compact(array_merge([
            'natureza_operacao' => FiscalSaidaDefaults::naturezaDoConjunto(
                $familiasNat,
                FiscalSaidaDefaults::natureza($familia),
            ),
            'data_emissao' => $emissao,
            'tipo_documento' => 1,
            'finalidade_emissao' => 1,
            'local_destino' => $ufEmp === $ufDest ? 1 : 2,
            'consumidor_final' => $dest->consumidor_final ? 1 : 0,
            'presenca_comprador' => FiscalSaidaDefaults::PRESENCA_COMPRADOR,
            'cnpj_emitente' => preg_replace('/\D/', '', (string) $empresa->cnpj),
            'nome_destinatario' => $dest->razao_social,
            'cnpj_destinatario' => strlen($doc) === 14 ? $doc : null,
            'cpf_destinatario' => strlen($doc) === 11 ? $doc : null,
            'inscricao_estadual_destinatario' => ParceiroFiscalRules::isIeNumerica($ie)
                ? preg_replace('/\D/', '', (string) $ie)
                : null,
            'indicador_inscricao_estadual_destinatario' => $ind,
            'email_destinatario' => $dest->email_xml ?: $dest->email,
            'logradouro_destinatario' => $enderecoDest['logradouro'],
            'numero_destinatario' => $enderecoDest['numero'],
            'complemento_destinatario' => $enderecoDest['complemento'],
            'bairro_destinatario' => $enderecoDest['bairro'],
            'municipio_destinatario' => $enderecoDest['municipio'],
            'uf_destinatario' => $enderecoDest['uf'],
            'cep_destinatario' => $enderecoDest['cep'],
            'codigo_municipio_destinatario' => $enderecoDest['ibge'],
            'pais_destinatario' => FiscalSaidaDefaults::PAIS,
            'serie' => FiscalSaidaDefaults::SERIE_NFE,
            'items' => $mapped,
            'valor_produtos' => $valorProdutos,
            'valor_desconto' => $valorDesc > 0 ? $valorDesc : null,
            'valor_total' => (float) $valor,
            'modalidade_frete' => $modFrete,
            'informacoes_adicionais_contribuinte' => $this->infAdicionais($fat),
            '_meta' => [
                'ref' => $ref,
                'hub' => 'focusnfe',
                'doc' => 'nfe',
                'faturamento' => $fat->codigo,
            ],
        ], $transpFocus));

        if (is_array($volTransp)) {
            $vol = array_filter([
                'quantidade' => ($volTransp['quantidade'] ?? null) !== null
                    ? (string) $volTransp['quantidade']
                    : null,
                'especie' => $volTransp['especie'] ?? null,
                'marca' => $volTransp['marca'] ?? null,
                'numeracao' => NfeVolumeNumeracao::paraXml(
                    isset($volTransp['numeracao']) ? (string) $volTransp['numeracao'] : null
                ),
                'peso_liquido' => $volTransp['peso_liquido'] ?? null,
                'peso_bruto' => $volTransp['peso_bruto'] ?? null,
            ], fn ($v) => $v !== null && $v !== '');
            if ($vol !== []) {
                $payload['volumes'] = [$vol];
            }
        }

        $fat->loadMissing(['titulos', 'adiantamentoTitulo']);
        $cobr = $this->cobranca->montar($fat, $valor);
        $formas = [];
        foreach ($cobr['pagamentos'] as $pag) {
            $formas[] = [
                'indicador_pagamento' => (int) $pag['ind_pag'],
                'forma_pagamento' => (int) $pag['t_pag'],
                'valor_pagamento' => (float) $pag['v_pag'],
            ];
        }
        $payload['formas_pagamento'] = $formas !== [] ? $formas : [[
            'indicador_pagamento' => 0,
            'forma_pagamento' => 90,
            'valor_pagamento' => (float) $valor,
        ]];
        if ($cobr['duplicatas'] !== []) {
            $payload['duplicatas'] = array_map(static fn (array $d): array => [
                'numero' => $d['numero'],
                'data_vencimento' => $d['vencimento'],
                'valor' => (float) $d['valor'],
            ], $cobr['duplicatas']);
        }

        return ['payload' => $payload, 'http' => $this->paraEnvio($payload)];
    }

    /**
     * S/N só quando o restante do endereço já fecha o schema. Campo vazio não vira "S/N" na prévia.
     *
     * @return array{
     *     logradouro: ?string,
     *     numero: ?string,
     *     complemento: ?string,
     *     bairro: ?string,
     *     municipio: ?string,
     *     uf: ?string,
     *     cep: ?string,
     *     ibge: ?string
     * }
     */
    private function enderecoDestinatario(Parceiro $dest, string $ufDest): array
    {
        $normal = NfeEnderecoSchema::paraXml(NfeEnderecoSchema::ler($dest));
        if ($normal !== null) {
            return $normal;
        }

        $texto = static fn (mixed $valor): ?string => ($t = trim((string) ($valor ?? ''))) !== '' ? $t : null;
        $digitos = static fn (mixed $valor): ?string => ($d = preg_replace('/\D/', '', (string) ($valor ?? '')) ?: '') !== '' ? $d : null;

        return [
            'logradouro' => $texto($dest->logradouro),
            'numero' => $texto($dest->numero),
            'complemento' => $texto($dest->complemento),
            'bairro' => $texto($dest->bairro),
            'municipio' => $texto($dest->municipio),
            'uf' => $ufDest !== '' ? $ufDest : null,
            'cep' => $digitos($dest->cep),
            'ibge' => $digitos($dest->ibge),
        ];
    }

    private function modalidadeFreteDoFat(Faturamento $fat): int
    {
        $raw = $fat->mod_frete;
        if ($raw !== null && $raw !== '' && in_array((string) $raw, Faturamento::MOD_FRETES, true)) {
            return (int) $raw;
        }

        return FiscalSaidaDefaults::MODALIDADE_FRETE_SEM;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     * @return array{payload: array<string, mixed>, http: array<string, mixed>}
     */
    public function nfse(Empresa $empresa, Parceiro $toma, Faturamento $fat, array $itens, string $ref): array
    {
        $doc = preg_replace('/\D/', '', (string) $toma->cnpj_cpf) ?: '';
        $munEmp = preg_replace('/\D/', '', (string) $empresa->ibge) ?: '';
        $munToma = preg_replace('/\D/', '', (string) $toma->ibge) ?: '';
        $imPrest = preg_replace('/\D/', '', (string) ($empresa->im ?? '')) ?: '';
        $imToma = preg_replace('/\D/', '', (string) ($toma->im ?? '')) ?: '';
        $valor = $this->soma($itens);
        $desconto = PadraoDecimal::roundHalfUp(
            (string) ($fat->valor_desconto ?? '0'),
            PadraoDecimal::SCALE_MONEY
        );
        if (bccomp($desconto, (string) $valor, PadraoDecimal::SCALE_MONEY) > 0) {
            $desconto = PadraoDecimal::roundHalfUp((string) $valor, PadraoDecimal::SCALE_MONEY);
        }
        $desc = implode('; ', array_map(
            fn (array $i) => (string) $i['descricao'],
            $itens
        ));
        $emissao = now()->timezone('America/Sao_Paulo')->format('Y-m-d\TH:i:sP');
        $crt = (int) ($empresa->crt ?? 1);
        $opSimp = in_array($crt, [1, 2, 4], true) ? 3 : 1;
        $espec = is_array($itens[0]['especificacao'] ?? null) ? $itens[0]['especificacao'] : [];
        $cTrib = preg_replace('/\D/', '', (string) ($espec['codigo_tributacao_nacional_iss'] ?? '')) ?: FiscalSaidaDefaults::C_TRIB_NAC;
        $nbs = preg_replace('/\D/', '', (string) ($espec['codigo_nbs'] ?? '')) ?: FiscalSaidaDefaults::C_NBS;

        $payload = $this->compact([
            'data_emissao' => $emissao,
            'serie_dps' => FiscalSaidaDefaults::SERIE_DPS,
            'data_competencia' => now()->timezone('America/Sao_Paulo')->toDateString(),
            'emitente_dps' => 1,
            'codigo_municipio_emissora' => (int) $munEmp,
            'cnpj_prestador' => preg_replace('/\D/', '', (string) $empresa->cnpj),
            'inscricao_municipal_prestador' => $imPrest !== '' ? $imPrest : null,
            'codigo_opcao_simples_nacional' => $opSimp,
            'cnpj_tomador' => strlen($doc) === 14 ? $doc : null,
            'cpf_tomador' => strlen($doc) === 11 ? $doc : null,
            'nome_tomador' => $toma->razao_social,
            'email_tomador' => $toma->email_xml ?: $toma->email,
            'inscricao_municipal_tomador' => $imToma !== '' ? $imToma : null,
            'logradouro_tomador' => $toma->logradouro,
            'numero_tomador' => $toma->numero ?: 'S/N',
            'bairro_tomador' => $toma->bairro,
            'cep_tomador' => preg_replace('/\D/', '', (string) $toma->cep),
            'codigo_municipio_tomador' => $munToma !== '' ? $munToma : null,
            'uf_tomador' => strtoupper(trim((string) $toma->uf)),
            'codigo_municipio_prestacao' => $munEmp,
            'codigo_tributacao_nacional_iss' => $cTrib,
            'codigo_nbs' => $nbs,
            'descricao_servico' => mb_substr($desc !== '' ? $desc : 'Serviço', 0, 2000),
            'valor_servico' => $valor,
            'desconto_incondicionado' => bccomp($desconto, '0', PadraoDecimal::SCALE_MONEY) > 0
                ? (float) $desconto
                : null,
            'tributacao_iss' => FiscalSaidaDefaults::TRIBUTACAO_ISS,
            'informacoes_complementares' => $this->infAdicionais($fat),
            '_meta' => [
                'ref' => $ref,
                'hub' => 'focusnfe',
                'doc' => 'nfsen',
                'faturamento' => $fat->codigo,
            ],
        ]);

        return ['payload' => $payload, 'http' => $this->paraEnvio($payload)];
    }

    /**
     * JSON que o POST Focus recebe — sem `_meta` interno.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function paraEnvio(array $payload): array
    {
        $copy = $payload;
        unset($copy['_meta']);

        return $copy;
    }

    /**
     * @param  list<FaturamentoItem>  $rows
     * @return list<array<string, mixed>>
     */
    public function itensParaPayload(iterable $rows): array
    {
        if ($rows instanceof \Illuminate\Support\Collection) {
            $rows->loadMissing(['pedidoItem.ordensProducao', 'pedidoItem.produtoPa']);
        } elseif (is_array($rows)) {
            (new \Illuminate\Database\Eloquent\Collection($rows))
                ->loadMissing(['pedidoItem.ordensProducao', 'pedidoItem.produtoPa']);
        }

        $out = [];
        foreach ($rows as $i) {
            $pedidoItem = $i->pedidoItem;
            $qtde = (string) $i->qtde;
            $familia = $i->familia_fiscal ?: $pedidoItem?->familia_fiscal;
            $linha = [
                'id' => $i->id,
                'pedido_item_id' => $i->pedido_item_id,
                'descricao' => $i->descricao,
                'unidade' => $i->unidade,
                'qtde' => $qtde,
                'preco_unitario' => (string) $i->preco_unitario,
                'valor' => (string) $i->valor,
                'familia_fiscal' => $familia,
                'especificacao' => is_array($pedidoItem?->especificacao) ? $pedidoItem->especificacao : [],
                'produto_pa_id' => $pedidoItem?->produto_pa_id,
                'produto' => $pedidoItem?->produtoPa,
            ];
            if (NfePaQtdeModalidade::ehFamiliaPa($familia !== null ? (string) $familia : null)) {
                $linha['modelos_fiscais'] = NfeModelosFiscais::doPedidoItem($pedidoItem, $qtde);
            }
            $out[] = $linha;
        }

        return $out;
    }

    /**
     * Itens da NF-e: só PA/REV. Setup (matriz/faca/arte) some da grade e entra no unitário.
     * Depois: N `det` por modelo quando houver N≥2 artes.
     *
     * @param  list<FaturamentoItem>|iterable<int, FaturamentoItem>  $rows
     * @return list<array<string, mixed>>
     */
    public function itensFiscaisParaPayload(iterable $rows, ?Faturamento $fat = null): array
    {
        try {
            $itens = ItensFiscaisNfe::expandirPorModelo(
                ItensFiscaisNfe::consolidar($this->itensParaPayload($rows))
            );
        } catch (\InvalidArgumentException $e) {
            throw \Illuminate\Validation\ValidationException::withMessages([
                'nfe_modelos' => [$e->getMessage()],
            ]);
        }
        if ($fat === null) {
            return $itens;
        }

        return ItensFiscaisNfe::aplicarDescontoDocumento(
            $itens,
            PadraoDecimal::roundHalfUp((string) ($fat->valor_desconto ?? '0'), PadraoDecimal::SCALE_MONEY)
        );
    }

    /**
     * @param  array<string, mixed>  $linha
     */
    private function produtoDaLinha(array $linha): ?Produto
    {
        $p = $linha['produto'] ?? null;

        return $p instanceof Produto ? $p : null;
    }

    private function ncm(?Produto $produto): string
    {
        $ncm = preg_replace('/\D/', '', (string) ($produto?->ncm ?? '')) ?: '';

        return strlen($ncm) >= 8 ? substr($ncm, 0, 8) : FiscalSaidaDefaults::NCM_ETIQUETA;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function soma(array $itens): float
    {
        $acc = '0.00';
        foreach ($itens as $i) {
            $acc = bcadd($acc, (string) $i['valor'], PadraoDecimal::SCALE_MONEY);
        }

        return (float) $acc;
    }

    /**
     * @param  list<array<string, mixed>>  $itens
     */
    private function somaDesconto(array $itens): float
    {
        $acc = '0.00';
        foreach ($itens as $i) {
            $acc = bcadd($acc, (string) ($i['valor_desconto'] ?? '0'), PadraoDecimal::SCALE_MONEY);
        }

        return (float) PadraoDecimal::roundHalfUp($acc, PadraoDecimal::SCALE_MONEY);
    }

    /**
     * infCpl somente: Pedido · Ped. cliente · Fatura · informações fiscais.
     * Detalhe de rolos/etiq. fica nas Inf. adicionais do item (infAdProd).
     */
    private function infAdicionais(Faturamento $fat): string
    {
        $fat->loadMissing(['pedido', 'empresa']);
        $ped = trim((string) ($fat->pedido?->codigo ?? ''));
        $crt = (int) ($fat->empresa?->crt ?? 1);
        $parts = array_filter([
            $ped !== '' ? 'Pedido '.$ped : null,
            NfeItemTexto::complementoPedidoCliente($fat->pedido?->pedido_cliente),
            'Fatura '.$fat->codigo,
            NfeItemTexto::complementoTributos($crt),
        ], static fn ($p) => $p !== null && $p !== '');

        return implode(' · ', $parts);
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function compact(array $payload): array
    {
        $out = [];
        foreach ($payload as $k => $v) {
            if ($v === null || $v === '') {
                continue;
            }
            $out[$k] = $v;
        }

        return $out;
    }
}
