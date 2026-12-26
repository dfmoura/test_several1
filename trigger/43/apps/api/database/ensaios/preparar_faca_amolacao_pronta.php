<?php

/**
 * Ensaio local: deixa o ciclo de amolação pronto para testar no Mapa de facas.
 * Facas da NF-e 43401 / NFS-e 10536 ficam Em amolação.
 * Documentos permanecem nas caixas — o vínculo é humano.
 * Não chama receber(), não gera título, não emite remessa.
 */

use App\Models\DfeDocumento;
use App\Models\Empresa;
use App\Models\NfseTomada;
use App\Models\OrcFacaAmolacao;
use App\Models\OrcMapaFaca;
use App\Models\User;
use App\Services\Comercial\FacaAmolacaoService;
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
app()->instance('empresa', $emp);

$svc = app(FacaAmolacaoService::class);
if (! $svc->tablesReady()) {
    fwrite(STDERR, "Tabelas de amolação ausentes — rode as migrations.\n");
    exit(1);
}

$acharFaca = static function (int $empresaId, string $medida, string $formato, ?string $fornecedor = null): OrcMapaFaca {
    $q = OrcMapaFaca::query()
        ->where('empresa_id', $empresaId)
        ->where('ativo', true)
        ->where('medida', $medida)
        ->where('formato', $formato);
    if ($fornecedor !== null) {
        $pref = (clone $q)->where('fornecedor', $fornecedor)->orderBy('id')->first();
        if ($pref) {
            return $pref;
        }
    }
    $row = $q->orderBy('id')->first();
    if ($row === null) {
        fwrite(STDERR, "Faca {$medida} {$formato} ausente no mapa da EMP-00001\n");
        exit(1);
    }

    return $row;
};

$faca105 = $acharFaca((int) $emp->id, '10,5X5,1', 'ESPECIAL');
$faca307 = $acharFaca((int) $emp->id, '30,7X10,5', 'ESPECIAL', 'PERFIL');
$facaLivre = $acharFaca((int) $emp->id, '10,5X5,1', 'DESENHADA', 'PERFIL');

$aberta = OrcFacaAmolacao::query()
    ->where('empresa_id', $emp->id)
    ->where('situacao', OrcFacaAmolacao::SITUACAO_ENVIADA)
    ->whereHas('itens', fn ($q) => $q->whereIn('mapa_faca_id', [$faca105->id, $faca307->id]))
    ->with('itens')
    ->orderByDesc('id')
    ->first();

if ($aberta === null) {
    foreach ([$faca105, $faca307] as $faca) {
        if ($svc->facaEmAberto((int) $faca->id, (int) $emp->id)) {
            fwrite(STDERR, "Faca #{$faca->id} já está em outro envio aberto.\n");
            exit(1);
        }
    }
    if ($svc->facaEmAberto((int) $facaLivre->id, (int) $emp->id)) {
        fwrite(STDERR, "Faca livre #{$facaLivre->id} está em amolação — cancele ou retorne antes do ensaio.\n");
        exit(1);
    }

    $criada = $svc->enviar([
        'mapa_faca_ids' => [$faca105->id, $faca307->id],
        'prestador' => 'PERFIL INDUSTRIA DE FACAS ROTATIVAS LTDA',
        'os_prestador' => '18980/18981',
        'enviado_em' => now('America/Sao_Paulo')->toDateString(),
        'obs' => 'Ensaio amolação — vincular NFS-e 10536 e NF-e 43401. Sem estoque.',
    ]);
    $aberta = OrcFacaAmolacao::query()->with('itens')->findOrFail((int) $criada['id']);
}

$nfse = NfseTomada::query()
    ->where('empresa_id', $emp->id)
    ->where('numero', '10536')
    ->first();
$dfe = DfeDocumento::query()
    ->where('empresa_id', $emp->id)
    ->where('numero', '43401')
    ->first();

if ($nfse === null || $nfse->situacao !== NfseTomada::SITUACAO_CAIXA) {
    fwrite(STDERR, "NFS-e 10536 precisa estar NA_CAIXA para o ensaio.\n");
    exit(1);
}
if ($dfe === null || $dfe->situacao !== DfeDocumento::SITUACAO_DISPONIVEL || ! $dfe->temXml()) {
    fwrite(STDERR, "NF-e 43401 precisa estar DISPONIVEL com XML para o ensaio.\n");
    exit(1);
}

echo 'AMO='.$aberta->codigo." id={$aberta->id} situacao={$aberta->situacao}\n";
echo "FACA_105={$faca105->id} {$faca105->medida} {$faca105->formato} N={$faca105->n_facas}\n";
echo "FACA_307={$faca307->id} {$faca307->medida} {$faca307->formato} N={$faca307->n_facas}\n";
echo "FACA_LIVRE={$facaLivre->id} {$facaLivre->medida} {$facaLivre->formato} N={$facaLivre->n_facas}\n";
echo "NFSE={$nfse->id} {$nfse->numero} {$nfse->situacao} R$ {$nfse->valor_total}\n";
echo "DFE={$dfe->id} {$dfe->numero} {$dfe->situacao} R$ {$dfe->valor_total}\n";
