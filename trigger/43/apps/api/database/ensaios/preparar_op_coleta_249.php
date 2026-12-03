<?php

/**
 * Ensaio local: OP com papel 8,3 cm × 3 col = 249 mm e bobinas físicas 250 mm (partida).
 * Valida mm canônico (bcmath) + coleta cabível — lista NÃO fica vazia por 249 vs 250.
 * Idempotente: PED-2026-24901 / OP-2026-24901.
 */

use App\Models\Empresa;
use App\Models\EstoqueEndereco;
use App\Models\EstoqueLote;
use App\Models\EstoqueSaldo;
use App\Models\Orcamento;
use App\Models\OrdemProducao;
use App\Models\OrdemProducaoMaterial;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\ProdutoGrupo;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Producao\OrdemProducaoService;
use App\Support\PadraoDecimal;

$emp = Empresa::query()->where('codigo', 'EMP-00001')->first();
if ($emp === null) {
    fwrite(STDERR, "EMP-00001 ausente\n");
    exit(1);
}

$par = Parceiro::query()
    ->where('empresa_id', $emp->id)
    ->where('papel_cliente', true)
    ->where('situacao', 'ATIVO')
    ->orderBy('id')
    ->first();
if ($par === null) {
    fwrite(STDERR, "Parceiro cliente ausente nesta empresa.\n");
    exit(1);
}

$flm = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'MP-FLM-001')
    ->where('situacao', 'ATIVO')
    ->first();
$lam = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'MP-LAM-003')
    ->where('situacao', 'ATIVO')
    ->first();
if ($flm === null || $lam === null) {
    fwrite(STDERR, "MP-FLM-001 / MP-LAM-003 ausentes — rode seed de produtos.\n");
    exit(1);
}

$grupoFilme = ProdutoGrupo::query()->where('codigo', 'MP-FLM')->first();
$grupoLam = ProdutoGrupo::query()->where('codigo', 'MP-LAM')->first();
if ($grupoFilme === null || $grupoLam === null) {
    fwrite(STDERR, "Grupos MP-FLM / MP-LAM ausentes.\n");
    exit(1);
}
if ((int) $flm->grupo_id !== (int) $grupoFilme->id) {
    $flm->grupo_id = $grupoFilme->id;
    $flm->save();
}
if ((int) $lam->grupo_id !== (int) $grupoLam->id) {
    $lam->grupo_id = $grupoLam->id;
    $lam->save();
}

$caixa = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'EMB-CX-001')
    ->where('situacao', 'ATIVO')
    ->first();
$pa = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'like', 'PA-ETQ%')
    ->where('situacao', 'ATIVO')
    ->orderBy('codigo')
    ->first();
if ($caixa === null || $pa === null) {
    fwrite(STDERR, "EMB-CX-001 ou PA-ETQ ausente.\n");
    exit(1);
}

$codigoPed = 'PED-2026-24901';
$codigoOp = 'OP-2026-24901';
$codigoOrc = 'ORC-2026-24901';
$qtde = '2000.0000';

$faixa = [
    'quantidade' => 2000,
    'valor_etiqueta' => '700.00',
    'valor_matriz' => '0.00',
    'valor_total' => '700.00',
    'comissao' => '0.00',
    'rolos' => 2,
    'etiq_por_rolo' => 1000,
    'metragem' => 100,
    'm2' => '20',
    'caixas' => 2,
    'caixa_medida' => '400X300X200',
];

// 8,3 cm × 3 = 249 mm (spec comercial). Bobinas físicas 250 mm → partida.
$input = [
    'condicao_pagamento' => '28 DDL',
    'forma_pagamento' => 'PIX',
    'modo_entrega' => 'RETIRAR',
    'medida' => '83X50',
    'largura_cm' => '8.3',
    'puxada_cm' => 5,
    'colunas' => 3,
    'coluna_rebobinacao' => 1,
    'papel' => 'BOPP BRILHO COLACRIL AC TC',
    'cores' => 4,
    'acabamento' => 'LAMINACAO FOSCA + VERNIZ',
    'tubete' => '3"',
    'etiq_por_rolo' => 1000,
    'saida_etiqueta' => 'ESQUERDA',
    'modelos' => 1,
    'papel_produto_id' => $flm->id,
    'acabamento_produto_id' => $lam->id,
];

$espec = [
    'medida' => '83X50',
    'largura_cm' => '8.3',
    'puxada_cm' => 5,
    'colunas' => 3,
    'coluna_rebobinacao' => 1,
    'papel' => 'BOPP BRILHO COLACRIL AC TC',
    'cores' => 4,
    'acabamento' => 'LAMINACAO FOSCA + VERNIZ',
    'tubete' => '3"',
    'etiq_por_rolo' => 1000,
    'saida_etiqueta' => 'ESQUERDA',
    'modelos' => 1,
    'faixa' => $faixa,
    'faixa_index' => 0,
    'papel_produto_id' => $flm->id,
    'acabamento_produto_id' => $lam->id,
];

$end = EstoqueEndereco::query()
    ->where('empresa_id', $emp->id)
    ->where('ativo', true)
    ->orderBy('id')
    ->first();
if ($end === null) {
    fwrite(STDERR, "Endereço de estoque ausente — rode: make seed-estoque-enderecos\n");
    exit(1);
}

// Bobina física 250 mm (partida sobre papel 249 mm). Área cobre o planejado.
$larguraMm = '250.00';
$comprimentoM = '1000.00';
$qtdeBobina = PadraoDecimal::roundHalfUp(
    bcmul(bcdiv($larguraMm, '1000', 8), $comprimentoM, PadraoDecimal::SCALE_QTY + 4),
    PadraoDecimal::SCALE_QTY
);

$garantirBobina = static function (
    Produto $produto,
    string $codigo,
    string $qtde,
    string $L,
    string $C,
    EstoqueEndereco $end,
    Empresa $emp,
): EstoqueLote {
    $lote = EstoqueLote::query()->firstOrNew([
        'empresa_id' => $emp->id,
        'produto_id' => $produto->id,
        'codigo' => $codigo,
    ]);
    $lote->qtde = $qtde;
    $lote->unidade = $produto->unidade_interna ?? 'M2';
    $lote->data_entrada = $lote->data_entrada ?? now()->toDateString();
    $lote->origem_tipo = $lote->origem_tipo ?: EstoqueLote::ORIGEM_VIRADA;
    $lote->largura_mm = $L;
    $lote->comprimento_m = $C;
    $lote->endereco_id = $end->id;
    if (! $lote->qr_token) {
        $lote->qr_token = bin2hex(random_bytes(8));
    }
    $lote->save();

    $sumLotes = PadraoDecimal::roundHalfUp(
        (string) EstoqueLote::query()
            ->where('empresa_id', $emp->id)
            ->where('produto_id', $produto->id)
            ->sum('qtde'),
        PadraoDecimal::SCALE_QTY
    );
    $saldo = EstoqueSaldo::query()->firstOrNew([
        'empresa_id' => $emp->id,
        'produto_id' => $produto->id,
    ]);
    $saldo->qtde = $sumLotes;
    $saldo->unidade = $produto->unidade_interna ?? 'M2';
    $saldo->custo_medio = $saldo->custo_medio ?: '10.000000';
    $saldo->save();

    return $lote;
};

$loteFlm = $garantirBobina($flm, 'VOL-249-FLM001', $qtdeBobina, $larguraMm, $comprimentoM, $end, $emp);
$loteLam = $garantirBobina($lam, 'VOL-249-LAM003', $qtdeBobina, $larguraMm, $comprimentoM, $end, $emp);

$saldoCx = EstoqueSaldo::query()->firstOrNew([
    'empresa_id' => $emp->id,
    'produto_id' => $caixa->id,
]);
if (bccomp((string) ($saldoCx->qtde ?? '0'), '2', 4) < 0) {
    $saldoCx->qtde = '20.0000';
}
$saldoCx->unidade = $caixa->unidade_interna ?? 'UN';
$saldoCx->custo_medio = $saldoCx->custo_medio ?: '1.000000';
$saldoCx->save();

$ped = Pedido::query()->where('empresa_id', $emp->id)->where('codigo', $codigoPed)->first();
if ($ped === null) {
    $orc = Orcamento::query()
        ->where('empresa_id', $emp->id)
        ->where('codigo', $codigoOrc)
        ->first();
    if ($orc === null) {
        $numero = 99420;
        while (Orcamento::query()->where('empresa_id', $emp->id)->where('ano', 2026)->where('numero', $numero)->exists()) {
            $numero++;
        }
        $orc = Orcamento::query()->create([
            'empresa_id' => $emp->id,
            'ano' => 2026,
            'numero' => $numero,
            'codigo' => $codigoOrc,
            'versao' => 1,
            'parceiro_id' => $par->id,
            'cliente_nome' => $par->razao_social,
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => AdiantamentoService::FIN_LIBERADO,
            'cobra_matriz' => false,
            'valor_matriz' => '0.00',
            'input_snapshot' => $input,
            'result_snapshot' => ['faixas' => [$faixa]],
            'prazo_entrega_dias' => 10,
            'validade_dias' => 7,
            'tolerancia_qtd_pct' => 20,
            'observacao' => 'Ensaio 249 mm papel × 250 mm bobina (partida).',
        ]);
    } else {
        $orc->status = Orcamento::STATUS_APROVADO;
        $orc->financeiro_status = AdiantamentoService::FIN_LIBERADO;
        $orc->input_snapshot = $input;
        $orc->result_snapshot = ['faixas' => [$faixa]];
        $orc->parceiro_id = $par->id;
        $orc->cliente_nome = $par->razao_social;
        $orc->observacao = 'Ensaio 249 mm papel × 250 mm bobina (partida).';
        $orc->save();
    }

    $ped = Pedido::query()->create([
        'empresa_id' => $emp->id,
        'codigo' => $codigoPed,
        'orcamento_id' => $orc->id,
        'parceiro_id' => $par->id,
        'status' => Pedido::STATUS_LIBERADO,
        'tolerancia_qtd_pct' => '20',
        'prazo_entrega_dias' => 10,
        'observacao' => 'Ensaio 249 mm papel × 250 mm bobina (partida).',
        'snapshot' => [
            'input' => $input,
            'faixa' => $faixa,
            'orcamento_codigo' => $codigoOrc,
            'orcamento_versao' => 1,
        ],
    ]);

    PedidoItem::query()->create([
        'empresa_id' => $emp->id,
        'pedido_id' => $ped->id,
        'ordem' => 1,
        'necessidade' => PedidoItem::NEC_PRODUCAO,
        'familia_fiscal' => 'PA-ETQ',
        'descricao' => '83X50 · BOPP · Laminação · 249 mm',
        'qtde_pedida' => $qtde,
        'qtde_produzida' => '0.0000',
        'qtde_faturavel' => '0.0000',
        'unidade' => 'UN',
        'preco_unitario' => '0.350000',
        'valor_total' => '700.00',
        'status' => PedidoItem::STATUS_PENDENTE,
        'produto_pa_id' => $pa->id,
        'especificacao' => $espec,
    ]);
} else {
    $ped->status = Pedido::STATUS_LIBERADO;
    $ped->parceiro_id = $par->id;
    $ped->snapshot = [
        'input' => $input,
        'faixa' => $faixa,
        'orcamento_codigo' => $codigoOrc,
        'orcamento_versao' => 1,
    ];
    $ped->observacao = 'Ensaio 249 mm papel × 250 mm bobina (partida).';
    $ped->save();

    $item = PedidoItem::query()->where('pedido_id', $ped->id)->orderBy('ordem')->firstOrFail();
    $opAbertaNoPed = OrdemProducao::query()
        ->where('pedido_id', $ped->id)
        ->whereIn('status', OrdemProducao::STATUSES_ABERTOS)
        ->exists();
    if (! $opAbertaNoPed) {
        $item->status = PedidoItem::STATUS_PENDENTE;
        $item->qtde_produzida = '0.0000';
        $item->qtde_faturavel = '0.0000';
    }
    $item->qtde_pedida = $qtde;
    $item->produto_pa_id = $pa->id;
    $item->especificacao = $espec;
    $item->descricao = '83X50 · BOPP · Laminação · 249 mm';
    $item->save();
}

$ped->refresh();
$item = PedidoItem::query()->where('pedido_id', $ped->id)->orderBy('ordem')->firstOrFail();
$svc = app(OrdemProducaoService::class);

$op = OrdemProducao::query()
    ->where('empresa_id', $emp->id)
    ->whereIn('status', OrdemProducao::STATUSES_ABERTOS)
    ->where('pedido_item_id', $item->id)
    ->orderByDesc('id')
    ->first();

if ($op === null) {
    if ($item->status !== PedidoItem::STATUS_PENDENTE
        && $item->status !== PedidoItem::STATUS_EM_PRODUCAO
    ) {
        $item->status = PedidoItem::STATUS_PENDENTE;
        $item->save();
    }
    $out = $svc->abrir($emp, $ped->fresh(), $item->fresh());
    $op = OrdemProducao::query()->findOrFail((int) ($out['id'] ?? 0));
    if (! OrdemProducao::query()
        ->where('empresa_id', $emp->id)
        ->where('codigo', $codigoOp)
        ->where('id', '!=', $op->id)
        ->exists()) {
        $op->codigo = $codigoOp;
        $op->save();
    }
}

$amarrar = static function (
    OrdemProducao $op,
    Empresa $emp,
    string $comp,
    Produto $produto,
    ?ProdutoGrupo $grupo,
    string $origem,
    string $qtdePlan,
    int $ordem,
): void {
    $linha = OrdemProducaoMaterial::query()
        ->where('ordem_producao_id', $op->id)
        ->where('componente', $comp)
        ->orderBy('ordem')
        ->first();
    if ($linha === null) {
        OrdemProducaoMaterial::query()->create([
            'empresa_id' => $emp->id,
            'ordem_producao_id' => $op->id,
            'produto_id' => $produto->id,
            'grupo_id' => $grupo?->id,
            'qtde_planejada' => $qtdePlan,
            'qtde_requisitada' => '0',
            'qtde_consumida' => '0',
            'qtde_retorno' => '0',
            'qtde_perda' => '0',
            'unidade' => 'M2',
            'componente' => $comp,
            'origem_texto' => $origem,
            'ordem' => $ordem,
        ]);

        return;
    }
    if ($linha->saida_movimento_id !== null) {
        fwrite(STDERR, "OP já tem {$comp} saído — cancele a OP ou use outro código.\n");
        exit(1);
    }
    $linha->produto_id = $produto->id;
    $linha->grupo_id = $grupo?->id;
    $linha->origem_texto = $origem;
    $linha->qtde_requisitada = '0';
    $linha->qtde_planejada = $qtdePlan;
    $linha->save();
};

$amarrar($op, $emp, 'PAPEL', $flm, $grupoFilme, 'BOPP BRILHO COLACRIL AC TC', '20.0000', 1);
$amarrar($op, $emp, 'ACABAMENTO', $lam, $grupoLam, 'LAMINACAO FOSCA + VERNIZ', '10.0000', 3);

$matCaixa = OrdemProducaoMaterial::query()
    ->where('ordem_producao_id', $op->id)
    ->where('componente', 'CAIXA')
    ->orderBy('ordem')
    ->first();
if ($matCaixa === null) {
    OrdemProducaoMaterial::query()->create([
        'empresa_id' => $emp->id,
        'ordem_producao_id' => $op->id,
        'produto_id' => $caixa->id,
        'qtde_planejada' => '2.0000',
        'qtde_requisitada' => '0',
        'qtde_consumida' => '0',
        'qtde_retorno' => '0',
        'qtde_perda' => '0',
        'unidade' => 'UN',
        'componente' => 'CAIXA',
        'origem_texto' => '400X300X200',
        'ordem' => 2,
    ]);
} elseif ($matCaixa->saida_movimento_id === null) {
    $matCaixa->produto_id = $caixa->id;
    $matCaixa->qtde_requisitada = '0';
    $matCaixa->qtde_planejada = '2.0000';
    $matCaixa->save();
}

$show = $svc->show($op->fresh());
$papel = collect($show['materiais'] ?? [])->firstWhere('componente', 'PAPEL');
$acab = collect($show['materiais'] ?? [])->firstWhere('componente', 'ACABAMENTO');
$nVolPapel = count($papel['retirada']['volumes'] ?? []);
$nCandPapel = count($papel['retirada']['candidatos'] ?? []);
$nVolAcab = count($acab['retirada']['volumes'] ?? []);

echo 'PED '.$ped->codigo.' id='.$ped->id." status={$ped->status}\n";
echo 'OP '.$op->fresh()->codigo.' id='.$op->id.' status='.$op->fresh()->status."\n";
echo 'URL /ordens-producao/'.$op->id."\n";
echo 'A buscar /estoque/retiradas/'.$op->id."\n";
$faixaPapel = $papel['retirada']['volumes'][0]['faixa'] ?? ($papel['retirada']['candidatos'][0]['faixa'] ?? '?');
echo 'Papel mm='.($show['pedido_item']['largura_mm'] ?? '?')
    .' · SKU '.$flm->codigo.' vol_fefo='.$nVolPapel.' cand='.$nCandPapel
    .' faixa='.$faixaPapel
    .' aguardando='.(empty($papel['aguardando_material']) ? 'nao' : 'sim')."\n";
echo 'Acabamento SKU '.$lam->codigo.' vol_fefo='.$nVolAcab
    .' aguardando='.(empty($acab['aguardando_material']) ? 'nao' : 'sim')."\n";
echo "Bobinas: {$loteFlm->codigo} / {$loteLam->codigo} · {$larguraMm} mm × {$comprimentoM} m ({$qtdeBobina} m²)\n";
echo "Esperado: papel 249,00 mm · bobina 250 mm entra (partida) · Usar sugestão / + volume.\n";
