<?php

/**
 * Ensaio local: garante OP com 3 modelos + arte_url (SVG) para testar
 * páginas de arte na Ficha da OP (/ficha-chao).
 *
 * Reaproveita PED/OP do ensaio de fecho (Maçã/Abacate/Limão).
 * Idempotente: regrava SVGs e amarra arte_url no item + snapshot.
 */

use App\Models\Empresa;
use App\Models\OrdemProducao;
use App\Models\Pedido;
use App\Models\PedidoItem;
use App\Support\ArteModeloUrl;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

require base_path('database/ensaios/preparar_op_fecho_modelos.php');

$emp = Empresa::query()->where('codigo', 'EMP-00001')->firstOrFail();

$op = OrdemProducao::query()
    ->where('empresa_id', $emp->id)
    ->where('codigo', 'like', 'OP-2026-FECHO%')
    ->whereIn('status', OrdemProducao::STATUSES_ABERTOS)
    ->orderByDesc('id')
    ->first();

if ($op === null) {
    fwrite(STDERR, "OP de ensaio fecho ausente após preparar_op_fecho_modelos.\n");
    exit(1);
}

$ped = Pedido::query()->find($op->pedido_id);
$item = PedidoItem::query()
    ->where('pedido_id', $op->pedido_id)
    ->where('id', $op->pedido_item_id)
    ->first()
    ?? PedidoItem::query()->where('pedido_id', $op->pedido_id)->orderBy('ordem')->first();

if ($ped === null || $item === null) {
    fwrite(STDERR, "PED/item da OP de ensaio ausente.\n");
    exit(1);
}

$cores = [
    1 => ['hex' => '#2e7d32', 'label' => 'Maça'],
    2 => ['hex' => '#558b2f', 'label' => 'Abacate'],
    3 => ['hex' => '#f9a825', 'label' => 'Limao'],
];

$disk = Storage::disk('local');
$refs = [];

foreach ($cores as $ordem => $meta) {
    $uuid = (string) Str::uuid();
    $arquivo = strtolower($uuid.'.svg');
    $path = sprintf('orc-artes/%d/%s', (int) $emp->id, $arquivo);
    $svg = <<<SVG
<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 400 240" width="400" height="240">
  <rect width="400" height="240" fill="#f7f7f5"/>
  <rect x="24" y="24" width="352" height="192" rx="12" fill="{$meta['hex']}" opacity="0.92"/>
  <text x="200" y="128" text-anchor="middle" font-family="Arial,sans-serif" font-size="36" font-weight="700" fill="#fff">{$meta['label']}</text>
  <text x="200" y="168" text-anchor="middle" font-family="Arial,sans-serif" font-size="16" fill="#fff" opacity="0.9">Arte ensaio · modelo {$ordem}</text>
</svg>
SVG;
    $disk->put($path, $svg);
    $refs[$ordem] = ArteModeloUrl::makeInternalRef((int) $emp->id, $arquivo);
}

$espec = is_array($item->especificacao) ? $item->especificacao : [];
$modelos = is_array($espec['modelos_composicao'] ?? null) ? $espec['modelos_composicao'] : [];
if ($modelos === []) {
    $modelos = [
        ['ordem' => 1, 'nome' => 'Maçã verde', 'percentual' => 50, 'valor_arte' => 0, 'tintas' => ['Verde']],
        ['ordem' => 2, 'nome' => 'Abacate', 'percentual' => 30, 'valor_arte' => 0, 'tintas' => ['Verde']],
        ['ordem' => 3, 'nome' => 'Limão', 'percentual' => 20, 'valor_arte' => 0, 'tintas' => ['Amarelo']],
    ];
}

foreach ($modelos as $i => $row) {
    $ordem = (int) ($row['ordem'] ?? ($i + 1));
    if (! isset($refs[$ordem])) {
        continue;
    }
    $modelos[$i]['arte_url'] = $refs[$ordem];
}

$espec['modelos_composicao'] = $modelos;
$espec['modelos'] = count($modelos);
$item->especificacao = $espec;
$item->save();

$snap = is_array($ped->snapshot) ? $ped->snapshot : [];
$input = is_array($snap['input'] ?? null) ? $snap['input'] : [];
$input['modelos_composicao'] = $modelos;
$input['modelos'] = count($modelos);
$snap['input'] = $input;
$ped->snapshot = $snap;
$ped->save();

echo 'ARTES OP '.$op->codigo.' id='.$op->id."\n";
echo 'Ficha /ordens-producao/'.$op->id."/ficha-chao\n";
echo 'Artes: '.count($refs)." SVG (grade 2×2 na 2ª página)\n";
foreach ($modelos as $m) {
    $nome = (string) ($m['nome'] ?? '—');
    $ref = (string) ($m['arte_url'] ?? '');
    echo '  · '.$nome.' → '.$ref."\n";
}
