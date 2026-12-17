<?php

/**
 * Lab: deposita XML de teste + garante fornecedor/SKU/de-para para Montar OC.
 * Uso (no container app): php /caminho/seed-montar-oc-lab.php
 */

use App\Models\Empresa;
use App\Models\Parceiro;
use App\Models\Produto;
use App\Models\ProdutoFornecedorCodigo;
use App\Services\Compras\DfeImportXmlLocalService;

require __DIR__.'/../apps/api/vendor/autoload.php';
$app = require __DIR__.'/../apps/api/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();

$empresa = Empresa::query()
    ->where('cnpj', '01423183000110')
    ->orWhere('codigo', 'EMP-00001')
    ->first();

if (! $empresa) {
    fwrite(STDERR, "EMP RLP não encontrada\n");
    exit(1);
}

$empresa->cnpj = '01423183000110';
$empresa->save();

$xmlFile = __DIR__.'/nfe-deposito-teste-rlp.xml';
if (is_file($xmlFile)) {
    $xml = file_get_contents($xmlFile);
} else {
    $raw = file_get_contents(__DIR__.'/../apps/api/tests/fixtures/nfe_entrada_colacril_udi.xml');
    $xml = str_replace(
        ['58820046000137', 'ADESIVOS ETIQUETAS E ROTULOS UDI LT'],
        ['01423183000110', 'RLP ETIQUETAS AUTO ADESIVOS LTDA'],
        $raw,
    );
}

if (! is_string($xml) || trim($xml) === '') {
    fwrite(STDERR, "XML de lab indisponível\n");
    exit(1);
}

$emit = '03514129000106';
$cProd = '301A4G12N';

$forn = Parceiro::query()
    ->where('empresa_id', $empresa->id)
    ->get()
    ->first(fn (Parceiro $p) => preg_replace('/\D/', '', (string) $p->cnpj_cpf) === $emit);

if (! $forn) {
    $forn = Parceiro::query()->create([
        'empresa_id' => $empresa->id,
        'codigo' => 'PAR-COLACRIL',
        'tipo_pessoa' => 'PJ',
        'cnpj_cpf' => $emit,
        'razao_social' => 'AUTO ADES. PARANA S.A.',
        'nome_fantasia' => 'COLACRIL',
        'papel_fornecedor' => true,
        'situacao' => 'ATIVO',
        'cadastro_fiscal_completo' => true,
    ]);
    echo "fornecedor criado {$forn->codigo}\n";
} else {
    if (! $forn->papel_fornecedor) {
        $forn->papel_fornecedor = true;
        $forn->save();
    }
    echo "fornecedor ok {$forn->codigo}\n";
}

$prod = Produto::query()
    ->where('empresa_id', $empresa->id)
    ->where('codigo', 'MP-COLACRIL-BOPP')
    ->first();

if (! $prod) {
    $prod = Produto::query()->create([
        'empresa_id' => $empresa->id,
        'codigo' => 'MP-COLACRIL-BOPP',
        'familia' => 'MP',
        'grupo' => 'MP-GER',
        'descricao_fiscal' => 'COLACRIL BOPP METALIZADO (lab)',
        'descricao_comercial' => 'COLACRIL BOPP lab',
        'ncm' => '39199010',
        'unidade_comercial' => 'M2',
        'unidade_interna' => 'M2',
        'fator_conversao' => '1',
        'custo_medio' => '0',
        'situacao' => 'ATIVO',
    ]);
    echo "produto criado {$prod->codigo}\n";
} else {
    echo "produto ok {$prod->codigo}\n";
}

$depara = ProdutoFornecedorCodigo::query()
    ->where('empresa_id', $empresa->id)
    ->where('fornecedor_id', $forn->id)
    ->whereRaw('UPPER(c_prod) = ?', [mb_strtoupper($cProd)])
    ->first();

if (! $depara) {
    ProdutoFornecedorCodigo::query()->create([
        'empresa_id' => $empresa->id,
        'fornecedor_id' => $forn->id,
        'produto_id' => $prod->id,
        'c_prod' => $cProd,
        'x_prod' => 'COLACRIL_BOPP METALIZADOTC 50M/ADC210/GL52M',
    ]);
    echo "de-para criado {$cProd} -> {$prod->codigo}\n";
} else {
    echo "de-para ok {$cProd}\n";
}

$out = app(DfeImportXmlLocalService::class)->importarXml(
    $empresa,
    $xml,
    '01423183000110',
    true,
    'nfe-deposito-teste-rlp.xml',
    DfeImportXmlLocalService::ORIGEM_MANUAL,
);

echo "xml caixa: {$out['resultado']} id={$out['documento']->id}\n";
echo "READY EMP={$empresa->id} DOC={$out['documento']->id}\n";
