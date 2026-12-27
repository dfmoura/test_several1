<?php

/**
 * Ensaio local: pedido misto (etiqueta + revenda) para testar
 * A separar só pega, Embalagem PA dos rolos e Caixas do pedido no PED pronto.
 *
 * Idempotente em PED-2026-MISTO01. Não mexe em PED-2026-FECHO01.
 * Não desfaz pedido já faturado.
 * Saldo de ensaio só em EMB-CX-ENSAIO e REV-RIB-001.
 */

use App\Models\Empresa;
use App\Models\EmpresaContaFinanceira;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\NaturezaGerencial;
use App\Models\Orcamento;
use App\Models\OrdemProducao;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoCaixaEnvio;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Services\Cadastros\ParceiroFiscalRules;
use App\Services\Estoque\PedidoCaixasPedido;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Producao\PaEmbalagemService;
use App\Support\PadraoDecimal;

$emp = Empresa::query()->where('codigo', 'EMP-00001')->first();
if ($emp === null) {
    fwrite(STDERR, "EMP-00001 ausente\n");
    exit(1);
}

$cfin = EmpresaContaFinanceira::query()->where('empresa_id', $emp->id)->where('ativa', true)->exists();
$natPa = NaturezaGerencial::query()->where('codigo', '1.01.01')->exists();
$natRev = NaturezaGerencial::query()->where('codigo', '1.01.02')->exists();
if (! $cfin || ! $natPa || ! $natRev) {
    fwrite(STDERR, 'Pré-requisito: '
        .(! $cfin ? 'CFIN ativa ' : '')
        .(! $natPa ? 'natureza 1.01.01 ' : '')
        .(! $natRev ? 'natureza 1.01.02' : '')
        ."\n");
    exit(1);
}

$par = null;
foreach (Parceiro::query()->where('empresa_id', $emp->id)->where('papel_cliente', true)->where('situacao', 'ATIVO')->orderBy('id')->get() as $cand) {
    $eval = ParceiroFiscalRules::evaluate($cand->attributesToFiscalArray());
    if (! empty($eval['apto_emissao_nfe'])) {
        $par = $cand;
        break;
    }
}
if ($par === null) {
    fwrite(STDERR, "Parceiro apto para NF-e ausente nesta empresa.\n");
    exit(1);
}

$caixa = Produto::query()->firstOrCreate(
    ['empresa_id' => $emp->id, 'codigo' => 'EMB-CX-ENSAIO'],
    [
        'familia' => 'EMB',
        'descricao_fiscal' => 'CAIXA PAPELAO ENSAIO 400X300X200',
        'descricao_comercial' => 'Caixa ensaio 400x300x200',
        'unidade_comercial' => 'UN',
        'unidade_interna' => 'UN',
        'fator_conversao' => '1',
        'situacao' => 'ATIVO',
        'controla_lote' => false,
        'preco_tabela' => '99.000000',
        'custo_medio' => '2.500000',
        'atributos' => ['comp_mm' => '400', 'larg_mm' => '300', 'alt_mm' => '200'],
    ]
);
$caixa->familia = 'EMB';
$caixa->situacao = 'ATIVO';
$caixa->save();

$saldoCx = EstoqueSaldo::query()->firstOrNew([
    'empresa_id' => $emp->id,
    'produto_id' => $caixa->id,
]);
if (bccomp((string) ($saldoCx->qtde ?? '0'), '4', PadraoDecimal::SCALE_QTY) < 0) {
    $saldoCx->qtde = '12.0000';
}
$saldoCx->unidade = 'UN';
$saldoCx->custo_medio = $saldoCx->custo_medio ?: '2.500000';
$saldoCx->save();

$paSku = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'PA-ETQ-001')
    ->where('situacao', 'ATIVO')
    ->first();
if ($paSku === null) {
    fwrite(STDERR, "PA-ETQ-001 ausente — rode o cadastro de produtos.\n");
    exit(1);
}
$saldoPa = EstoqueSaldo::query()->firstOrNew([
    'empresa_id' => $emp->id,
    'produto_id' => $paSku->id,
]);
if (bccomp((string) ($saldoPa->qtde ?? '0'), '2000', PadraoDecimal::SCALE_QTY) < 0) {
    $saldoPa->qtde = '2000.0000';
}
$saldoPa->unidade = $paSku->unidade_interna ?: 'UN';
$saldoPa->custo_medio = $saldoPa->custo_medio ?: '0.120000';
$saldoPa->save();

$rev = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'REV-RIB-001')
    ->where('situacao', 'ATIVO')
    ->first();
if ($rev === null) {
    fwrite(STDERR, "REV-RIB-001 ausente — rode o cadastro de produtos.\n");
    exit(1);
}
$saldoRev = EstoqueSaldo::query()->firstOrNew([
    'empresa_id' => $emp->id,
    'produto_id' => $rev->id,
]);
if (bccomp((string) ($saldoRev->qtde ?? '0'), '4', PadraoDecimal::SCALE_QTY) < 0) {
    $saldoRev->qtde = '20.0000';
}
$saldoRev->unidade = $rev->unidade_interna ?: 'UN';
$saldoRev->custo_medio = $saldoRev->custo_medio ?: '12.000000';
$saldoRev->save();

$codigoPed = 'PED-2026-MISTO01';
$codigoOp = 'OP-2026-MISTO01';
$codigoOrc = 'ORC-2026-MISTO01';
$qtdePa = '2000.0000';
$qtdeRev = '4.0000';

$especPa = [
    'medida' => '100X50',
    'papel' => 'Couchê Brilho',
    'cores' => 4,
    'acabamento' => 'Verniz UV',
    'tubete' => '3"',
    'etiq_por_rolo' => 1000,
    'saida_etiqueta' => 'ESQUERDA',
    'modelos_composicao' => [
        ['nome' => 'Frente A'],
        ['nome' => 'Verso B'],
    ],
];
$descPa = '100X50 · Couchê Brilho · 4 cor(es) · Verniz UV · Q 2000';
$descRev = 'Ribbon CERA 110MM X 74M';

$ped = Pedido::query()->where('empresa_id', $emp->id)->where('codigo', $codigoPed)->first();
$fat = $ped
    ? Faturamento::query()->where('empresa_id', $emp->id)->where('pedido_id', $ped->id)->where('status', Faturamento::STATUS_CONFIRMADO)->first()
    : null;
if ($fat !== null) {
    echo "PED {$codigoPed} já faturado ({$fat->codigo}). Não foi desfeito.\n";
    echo "URL /pedidos/{$ped->id}\n";
    echo "URL /faturamentos/{$fat->id}\n";
    echo "Para repetir o ensaio, use outro código — este permanece no histórico.\n";
    exit(0);
}

$orcInput = [
    'condicao_pagamento' => '28 DDL',
    'forma_pagamento' => 'PIX',
    'modo_entrega' => 'RETIRAR',
    'itens' => [
        [
            'necessidade' => PedidoItem::NEC_PRODUCAO,
            'medida' => '100X50',
            'papel' => 'Couchê Brilho',
            'quantidade' => 2000,
        ],
        [
            'necessidade' => PedidoItem::NEC_REVENDA,
            'produto_id' => $rev->id,
            'produto_codigo' => $rev->codigo,
            'quantidade' => 4,
        ],
    ],
];
$orcResult = [
    'faixas' => [[
        'quantidade' => 2000,
        'valor_etiqueta' => '700.00',
        'valor_matriz' => '0.00',
        'valor_total' => '850.00',
        'rolos' => 2,
        'qtde_caixas' => 1,
        'rolos_por_caixa' => 12,
        'caixa_medida' => '400x300',
    ]],
];

if ($ped === null) {
    $orc = Orcamento::query()->where('empresa_id', $emp->id)->where('codigo', $codigoOrc)->first();
    if ($orc === null) {
        $numero = 99140;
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
            'valor_primeira_faixa' => '850.0000',
            'input_snapshot' => $orcInput,
            'result_snapshot' => $orcResult,
            'prazo_entrega_dias' => 5,
            'validade_dias' => 7,
            'tolerancia_qtd_pct' => 0,
            'observacao' => 'Ensaio misto: A separar pega a revenda; caixas do envio no pedido.',
        ]);
    }
    $ped = Pedido::query()->create([
        'empresa_id' => $emp->id,
        'codigo' => $codigoPed,
        'orcamento_id' => $orc->id,
        'parceiro_id' => $par->id,
        'status' => Pedido::STATUS_EM_PRODUCAO,
        'faixa_index' => 0,
        'tolerancia_qtd_pct' => '0',
        'prazo_entrega_dias' => 5,
        'observacao' => 'Ensaio misto: conferir os rolos na OP, separar a revenda, depois fechar as caixas do pedido.',
        'snapshot' => [
            'input' => $orcInput,
            'faixa' => $orcResult['faixas'][0],
        ],
    ]);
}

$snap = is_array($ped->snapshot) ? $ped->snapshot : [];
unset(
    $snap['separacao_revenda'],
    $snap['separacoes_revenda'],
    $snap[PedidoCaixasPedido::SNAP_KEY],
    $snap['caixas_envio_packing'],
);
$ped->status = Pedido::STATUS_EM_PRODUCAO;
$ped->parceiro_id = $par->id;
$ped->snapshot = $snap;
$ped->observacao = 'Ensaio misto: conferir os rolos na OP, separar a revenda, depois fechar as caixas do pedido.';
$ped->save();
PedidoCaixaEnvio::query()
    ->where('empresa_id', $emp->id)
    ->where('pedido_id', $ped->id)
    ->delete();

$itemPa = PedidoItem::query()->where('pedido_id', $ped->id)->where('necessidade', PedidoItem::NEC_PRODUCAO)->first();
if ($itemPa === null) {
    $itemPa = new PedidoItem([
        'empresa_id' => $emp->id,
        'pedido_id' => $ped->id,
        'ordem' => 1,
    ]);
}
$itemPa->empresa_id = $emp->id;
$itemPa->pedido_id = $ped->id;
$itemPa->ordem = 1;
$itemPa->necessidade = PedidoItem::NEC_PRODUCAO;
$itemPa->familia_fiscal = 'PA-ETQ';
$itemPa->descricao = $descPa;
$itemPa->especificacao = $especPa;
$itemPa->qtde_pedida = $qtdePa;
$itemPa->qtde_produzida = $qtdePa;
$itemPa->qtde_faturavel = $qtdePa;
$itemPa->unidade = 'UN';
$itemPa->preco_unitario = '0.350000';
$itemPa->valor_total = '700.00';
$itemPa->status = PedidoItem::STATUS_PRODUZIDO;
$itemPa->produto_pa_id = $paSku?->id;
$itemPa->save();

$itemRev = PedidoItem::query()->where('pedido_id', $ped->id)->where('necessidade', PedidoItem::NEC_REVENDA)->first();
if ($itemRev === null) {
    $itemRev = new PedidoItem([
        'empresa_id' => $emp->id,
        'pedido_id' => $ped->id,
        'ordem' => 2,
    ]);
}
$itemRev->empresa_id = $emp->id;
$itemRev->pedido_id = $ped->id;
$itemRev->ordem = 2;
$itemRev->necessidade = PedidoItem::NEC_REVENDA;
$itemRev->familia_fiscal = 'REV';
$itemRev->descricao = $descRev;
$itemRev->qtde_pedida = $qtdeRev;
$itemRev->qtde_produzida = '0.0000';
$itemRev->qtde_faturavel = '0.0000';
$itemRev->unidade = $rev->unidade_comercial ?: 'RL';
$itemRev->preco_unitario = '37.500000';
$itemRev->valor_total = '150.00';
$itemRev->status = PedidoItem::STATUS_PENDENTE;
$itemRev->produto_pa_id = $rev->id;
$itemRev->save();

$resultadoModelos = [
    ['ordem' => 1, 'nome' => 'Frente A', 'qtde_planejada' => '1000', 'qtde_boa' => '1000.0000', 'qtde_refugo' => '0.0000'],
    ['ordem' => 2, 'nome' => 'Verso B', 'qtde_planejada' => '1000', 'qtde_boa' => '1000.0000', 'qtde_refugo' => '0.0000'],
];

$op = OrdemProducao::query()->where('empresa_id', $emp->id)->where('codigo', $codigoOp)->first();
if ($op === null) {
    $op = OrdemProducao::query()->create([
        'empresa_id' => $emp->id,
        'codigo' => $codigoOp,
        'pedido_id' => $ped->id,
        'pedido_item_id' => $itemPa->id,
        'status' => OrdemProducao::STATUS_CONCLUIDA,
        'qtde_planejada' => $qtdePa,
        'qtde_boa' => $qtdePa,
        'qtde_refugo' => '0.0000',
        'resultado_modelos' => $resultadoModelos,
        'concluida_em' => now(),
    ]);
} else {
    $op->status = OrdemProducao::STATUS_CONCLUIDA;
    $op->pedido_id = $ped->id;
    $op->pedido_item_id = $itemPa->id;
    $op->qtde_planejada = $qtdePa;
    $op->qtde_boa = $qtdePa;
    $op->qtde_refugo = '0.0000';
    $op->resultado_modelos = $resultadoModelos;
    $op->concluida_em = $op->concluida_em ?? now();
    $op->save();
}

$embSvc = app(PaEmbalagemService::class);
$emb = $embSvc->vigenteDaOp($emp, $op);
if ($emb !== null) {
    $emb->bobinas()->delete();
    $emb->caixas()->delete();
    $emb->delete();
    $emb = null;
}

$ped->refresh();
$caixasPedido = app(PedidoCaixasPedido::class);

echo "PED {$ped->codigo} id={$ped->id} status={$ped->status}\n";
echo "URL /pedidos/{$ped->id}\n";
echo "OP {$op->codigo} id={$op->id} {$op->status}\n";
echo "URL /ordens-producao/{$op->id}\n";
echo 'EMB '.($emb?->codigo ?? 'ausente').' caixas_op='.($emb?->qtde_caixas ?? '—')."\n";
echo "REV item {$itemRev->id} {$itemRev->status}\n";
echo "URL /estoque/separacoes/{$itemRev->id}\n";
echo "Fila /estoque/separacoes\n";
echo "Caixa {$caixa->codigo} saldo={$saldoCx->fresh()->qtde}\n";
echo "PA {$paSku->codigo} saldo={$saldoPa->fresh()->qtde}\n";
echo "Revenda {$rev->codigo} saldo={$saldoRev->fresh()->qtde}\n";
echo 'Misto='.($caixasPedido->ehMisto($ped->fresh(['itens'])) ? '1' : '0')."\n";
echo "PED-2026-FECHO01 intocado.\n";
