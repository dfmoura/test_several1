<?php

/**
 * Ensaio local: deixa PED misto e PED só-PA prontos para faturar e emitir NF-e fake.
 * Usa os motores reais (embalar, A separar, caixas do pedido). Não desfaz FAT já confirmado.
 * Não mexe em PED-2026-FECHO01 nem em OP-2026-00001.
 */

use App\Models\Empresa;
use App\Models\EmpresaContaFinanceira;
use App\Models\EstoqueSaldo;
use App\Models\Faturamento;
use App\Models\NaturezaGerencial;
use App\Models\Orcamento;
use App\Models\OrdemProducao;
use App\Models\PaEmbalagem;
use App\Models\Parceiro;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Models\Produto;
use App\Models\User;
use App\Services\Cadastros\ParceiroFiscalRules;
use App\Services\Estoque\EstoqueSeparacaoRevendaService;
use App\Services\Estoque\PedidoCaixasPedido;
use App\Services\Financeiro\AdiantamentoService;
use App\Services\Financeiro\FaturamentoService;
use App\Services\Fiscal\FiscalSaidaDefaults;
use App\Services\Producao\PaEmbalagemService;
use App\Support\PadraoDecimal;
use Illuminate\Support\Facades\Auth;

$emp = Empresa::query()->where('codigo', 'EMP-00001')->first();
if ($emp === null) {
    fwrite(STDERR, "EMP-00001 ausente\n");
    exit(1);
}

$admin = User::query()->where('email', 'admin@retaetiquetas.com.br')->first();
if ($admin === null) {
    fwrite(STDERR, "Usuário admin@retaetiquetas.com.br ausente\n");
    exit(1);
}
Auth::login($admin);

$ensaioPa = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'PA-ETQ-ENSAIO-CX')
    ->first();
if ($ensaioPa && strlen(preg_replace('/\D/', '', (string) $ensaioPa->ncm) ?: '') !== 8) {
    $ensaioPa->ncm = '39191090';
    $ensaioPa->save();
    echo "NCM 39191090 gravado em PA-ETQ-ENSAIO-CX (SKU de ensaio).\n";
}

require __DIR__.'/preparar_ped_misto_caixas.php';

$pedMisto = Pedido::query()->where('empresa_id', $emp->id)->where('codigo', 'PED-2026-MISTO01')->first();
if ($pedMisto === null) {
    fwrite(STDERR, "PED-2026-MISTO01 ausente após o ensaio misto.\n");
    exit(1);
}

$fatMisto = Faturamento::query()
    ->where('empresa_id', $emp->id)
    ->where('pedido_id', $pedMisto->id)
    ->where('status', Faturamento::STATUS_CONFIRMADO)
    ->first();

if ($fatMisto === null) {
    $op = OrdemProducao::query()
        ->where('empresa_id', $emp->id)
        ->where('codigo', 'OP-2026-MISTO01')
        ->first();
    if ($op === null) {
        fwrite(STDERR, "OP-2026-MISTO01 ausente\n");
        exit(1);
    }

    $embSvc = app(PaEmbalagemService::class);
    $emb = $embSvc->vigenteDaOp($emp, $op);
    if ($emb === null || $emb->status !== PaEmbalagem::STATUS_CONFIRMADA) {
        $embSvc->confirmar($emp, $op->fresh(['pedido', 'pedidoItem']), ['qtde_bobinas' => 2]);
        $emb = $embSvc->vigenteDaOp($emp, $op->fresh());
    }
    echo 'EMB misto '.($emb?->codigo ?? '—')."\n";

    $itemRev = PedidoItem::query()
        ->where('pedido_id', $pedMisto->id)
        ->where('necessidade', PedidoItem::NEC_REVENDA)
        ->first();
    if ($itemRev === null) {
        fwrite(STDERR, "Item de revenda ausente no PED misto.\n");
        exit(1);
    }
    if ($itemRev->status === PedidoItem::STATUS_PENDENTE) {
        app(EstoqueSeparacaoRevendaService::class)->confirmar($emp, $itemRev, [], null, null);
    }

    $caixa = Produto::query()
        ->where('empresa_id', $emp->id)
        ->where('codigo', 'EMB-CX-ENSAIO')
        ->first();
    if ($caixa === null) {
        fwrite(STDERR, "EMB-CX-ENSAIO ausente\n");
        exit(1);
    }

    $pedMisto->refresh();
    $caixasPedido = app(PedidoCaixasPedido::class);
    if ($caixasPedido->linha($emp, $pedMisto->fresh(['itens'])) === null) {
        $caixasPedido->confirmar($emp, $pedMisto->fresh(['itens']), (int) $caixa->id, 1);
    }
}

$pedMisto = $pedMisto->fresh(['itens']);
$prevMisto = app(FaturamentoService::class)->preview($emp, $pedMisto);
echo 'PED '.$pedMisto->codigo.' '.$pedMisto->status.' id='.$pedMisto->id."\n";
echo 'URL /pedidos/'.$pedMisto->id."\n";
if ($fatMisto) {
    echo 'FAT misto já confirmado '.$fatMisto->codigo.' id='.$fatMisto->id."\n";
    echo 'URL /faturamentos/'.$fatMisto->id."\n";
} else {
    echo 'MISTO apto='.(int) ($prevMisto['apto'] ?? 0)
        .' fiscal='.(int) ($prevMisto['fiscal']['apto_emissao'] ?? 0)."\n";
    if (! empty($prevMisto['bloqueios'])) {
        echo 'MISTO bloqueios: '.implode(' | ', $prevMisto['bloqueios'])."\n";
    }
    if (! empty($prevMisto['fiscal']['pendencias'])) {
        echo 'MISTO fiscal: '.implode(' | ', $prevMisto['fiscal']['pendencias'])."\n";
    }
}

$cfin = EmpresaContaFinanceira::query()->where('empresa_id', $emp->id)->where('ativa', true)->exists();
$nat = NaturezaGerencial::query()->where('codigo', '1.01.01')->exists();
if (! $cfin || ! $nat) {
    fwrite(STDERR, "Pré-requisito PA: CFIN ou natureza 1.01.01\n");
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
    fwrite(STDERR, "Parceiro apto NF-e ausente\n");
    exit(1);
}

$paSku = Produto::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'PA-ETQ-001')
    ->where('situacao', 'ATIVO')
    ->first();
if ($paSku === null) {
    fwrite(STDERR, "PA-ETQ-001 ausente\n");
    exit(1);
}
if (strlen(preg_replace('/\D/', '', (string) $paSku->ncm) ?: '') !== 8) {
    fwrite(STDERR, "PA-ETQ-001 sem NCM de 8 dígitos\n");
    exit(1);
}

$saldoPa = EstoqueSaldo::query()->firstOrNew([
    'empresa_id' => $emp->id,
    'produto_id' => $paSku->id,
]);
if (bccomp((string) ($saldoPa->qtde ?? '0'), '5000', PadraoDecimal::SCALE_QTY) < 0) {
    $saldoPa->qtde = '5000.0000';
}
$saldoPa->unidade = $paSku->unidade_interna ?: 'UN';
$saldoPa->custo_medio = $saldoPa->custo_medio ?: '0.120000';
$saldoPa->save();

$codigoPedPa = 'PED-2026-NFPA02';
$codigoOpPa = 'OP-2026-NFPA02';
$codigoOrcPa = 'ORC-2026-NFPA02';
$qtdePa = '5000.0000';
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
$descPa = '100X50 · Couchê Brilho · 4 cor(es) · Verniz UV · Q 5000';

$pedPa = Pedido::query()->where('empresa_id', $emp->id)->where('codigo', $codigoPedPa)->first();
$fatPa = $pedPa
    ? Faturamento::query()->where('empresa_id', $emp->id)->where('pedido_id', $pedPa->id)->where('status', Faturamento::STATUS_CONFIRMADO)->first()
    : null;

if ($fatPa === null) {
    if ($pedPa === null) {
        $numero = 99150;
        while (Orcamento::query()->where('empresa_id', $emp->id)->where('ano', 2026)->where('numero', $numero)->exists()) {
            $numero++;
        }
        $orc = Orcamento::query()->create([
            'empresa_id' => $emp->id,
            'ano' => 2026,
            'numero' => $numero,
            'codigo' => $codigoOrcPa,
            'versao' => 1,
            'parceiro_id' => $par->id,
            'cliente_nome' => $par->razao_social,
            'status' => Orcamento::STATUS_APROVADO,
            'financeiro_status' => AdiantamentoService::FIN_LIBERADO,
            'cobra_matriz' => false,
            'valor_matriz' => '0.00',
            'valor_primeira_faixa' => '1750.0000',
            'input_snapshot' => [
                'condicao_pagamento' => '28 DDL',
                'forma_pagamento' => 'PIX',
                'modo_entrega' => 'RETIRAR',
            ],
            'result_snapshot' => ['faixas' => [[
                'quantidade' => 5000,
                'valor_etiqueta' => '1750.00',
                'valor_matriz' => '0.00',
                'valor_total' => '1750.00',
                'rolos' => 5,
                'qtde_caixas' => 1,
                'rolos_por_caixa' => 12,
            ]]],
            'prazo_entrega_dias' => 5,
            'validade_dias' => 7,
            'tolerancia_qtd_pct' => 0,
            'observacao' => 'Ensaio NF-e só PA — natureza e CFOP 5101.',
        ]);
        $pedPa = Pedido::query()->create([
            'empresa_id' => $emp->id,
            'codigo' => $codigoPedPa,
            'orcamento_id' => $orc->id,
            'parceiro_id' => $par->id,
            'status' => Pedido::STATUS_PRODUZIDO,
            'faixa_index' => 0,
            'tolerancia_qtd_pct' => '0',
            'prazo_entrega_dias' => 5,
            'observacao' => 'Ensaio NF-e só PA. Faturar e conferir XML.',
            'snapshot' => [
                'input' => [
                    'condicao_pagamento' => '28 DDL',
                    'forma_pagamento' => 'PIX',
                    'modo_entrega' => 'RETIRAR',
                ],
                'faixa' => [
                    'quantidade' => 5000,
                    'valor_etiqueta' => '1750.00',
                    'valor_total' => '1750.00',
                ],
            ],
        ]);
    }

    $itemPa = PedidoItem::query()->where('pedido_id', $pedPa->id)->where('necessidade', PedidoItem::NEC_PRODUCAO)->first();
    if ($itemPa === null) {
        $itemPa = new PedidoItem([
            'empresa_id' => $emp->id,
            'pedido_id' => $pedPa->id,
            'ordem' => 1,
        ]);
    }
    $itemPa->fill([
        'empresa_id' => $emp->id,
        'pedido_id' => $pedPa->id,
        'ordem' => 1,
        'necessidade' => PedidoItem::NEC_PRODUCAO,
        'familia_fiscal' => 'PA-ETQ',
        'produto_pa_id' => $paSku->id,
        'descricao' => $descPa,
        'especificacao' => $especPa,
        'qtde_pedida' => $qtdePa,
        'qtde_produzida' => $qtdePa,
        'qtde_faturavel' => $qtdePa,
        'unidade' => 'UN',
        'preco_unitario' => '0.350000',
        'valor_total' => '1750.00',
        'status' => PedidoItem::STATUS_PRODUZIDO,
    ]);
    $itemPa->save();
    $pedPa->status = Pedido::STATUS_PRODUZIDO;
    $pedPa->parceiro_id = $par->id;
    $pedPa->save();

    $resultadoModelos = [
        ['ordem' => 1, 'nome' => 'Frente A', 'qtde_planejada' => '3000', 'qtde_boa' => '3000.0000', 'qtde_refugo' => '0.0000'],
        ['ordem' => 2, 'nome' => 'Verso B', 'qtde_planejada' => '2000', 'qtde_boa' => '2000.0000', 'qtde_refugo' => '0.0000'],
    ];
    $opPa = OrdemProducao::query()->where('empresa_id', $emp->id)->where('codigo', $codigoOpPa)->first();
    if ($opPa === null) {
        $opPa = OrdemProducao::query()->create([
            'empresa_id' => $emp->id,
            'codigo' => $codigoOpPa,
            'pedido_id' => $pedPa->id,
            'pedido_item_id' => $itemPa->id,
            'status' => OrdemProducao::STATUS_CONCLUIDA,
            'qtde_planejada' => $qtdePa,
            'qtde_boa' => $qtdePa,
            'qtde_refugo' => '0.0000',
            'resultado_modelos' => $resultadoModelos,
            'concluida_em' => now(),
        ]);
    } else {
        $opPa->status = OrdemProducao::STATUS_CONCLUIDA;
        $opPa->pedido_id = $pedPa->id;
        $opPa->pedido_item_id = $itemPa->id;
        $opPa->qtde_boa = $qtdePa;
        $opPa->resultado_modelos = $resultadoModelos;
        $opPa->concluida_em = $opPa->concluida_em ?? now();
        $opPa->save();
    }

    $embSvc = app(PaEmbalagemService::class);
    $embPa = $embSvc->vigenteDaOp($emp, $opPa);
    if ($embPa === null || $embPa->status !== PaEmbalagem::STATUS_CONFIRMADA) {
        $caixaPa = Produto::query()->where('empresa_id', $emp->id)->where('codigo', 'EMB-CX-ENSAIO')->first();
        $embSvc->confirmar($emp, $opPa->fresh(['pedido', 'pedidoItem']), [
            'qtde_bobinas' => 5,
            'qtde_caixas' => 1,
            'caixa_produto_id' => $caixaPa?->id,
        ]);
    }
}

$pedPa = Pedido::query()->where('empresa_id', $emp->id)->where('codigo', $codigoPedPa)->first();
$fatPa = $pedPa
    ? Faturamento::query()->where('empresa_id', $emp->id)->where('pedido_id', $pedPa->id)->first()
    : null;
echo 'PED '.$pedPa->codigo.' '.$pedPa->status.' id='.$pedPa->id."\n";
echo 'URL /pedidos/'.$pedPa->id."\n";
if ($fatPa) {
    echo 'FAT PA '.$fatPa->codigo.' id='.$fatPa->id."\n";
    echo 'URL /faturamentos/'.$fatPa->id."\n";
} else {
    $prevPa = app(FaturamentoService::class)->preview($emp, $pedPa->fresh(['itens']));
    echo 'PA apto='.(int) ($prevPa['apto'] ?? 0)
        .' fiscal='.(int) ($prevPa['fiscal']['apto_emissao'] ?? 0)."\n";
    if (! empty($prevPa['bloqueios'])) {
        echo 'PA bloqueios: '.implode(' | ', $prevPa['bloqueios'])."\n";
    }
    if (! empty($prevPa['fiscal']['pendencias'])) {
        echo 'PA fiscal: '.implode(' | ', $prevPa['fiscal']['pendencias'])."\n";
    }
}

echo 'EMP CRT '.$emp->fresh()->crt.' · fake XML · natureza mista = '.FiscalSaidaDefaults::NATUREZA_MISTA."\n";
echo "PED-2026-FECHO01 e OP-2026-00001 intocados.\n";
