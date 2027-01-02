<?php

namespace App\Services\Entrada;

use App\Models\DocumentoEntrada;
use App\Models\Empresa;
use App\Models\User;
use App\Services\Estoque\EstoqueMovimentoService;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Parceiros\ParceiroService;
use App\Services\Produtos\ModeloService;
use App\Services\Produtos\ProdutoService;
use App\Services\Produtos\UnidadeEtiquetaService;
use App\Support\Cnpj;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

final class EntradaConfirmacaoService
{
    public function __construct(
        private readonly ParceiroService $parceiros,
        private readonly ProdutoService $produtos,
        private readonly ModeloService $modelos,
        private readonly EstoqueMovimentoService $estoque,
        private readonly EstoqueVolumeService $volumes,
        private readonly UnidadeEtiquetaService $unidadeEtiqueta,
    ) {}

    /**
     * @param  array{
     *   itens?: list<array{
     *     n_item:int,
     *     estoqueavel?: bool,
     *     produto_id?: int|null,
     *     modelo_id?: int|null,
     *     modelo_novo?: string|null,
     *     qcom_significa?: 'ETIQUETAS'|'ROLOS',
     *     composicao?: list<array{rolos?: int, etiquetas_por_rolo?: string|int|float}>|null,
     *     volumes?: list<array{qtde?: string|int|float}>|null
     *   }>|null,
     *   sobrescrever_emitente?: bool
     * }  $opts
     * @return array<string, mixed>
     */
    public function confirmar(DocumentoEntrada $doc, User $user, Empresa $empresa, array $opts = []): array
    {
        if ($doc->tipo !== 'NFE') {
            throw ValidationException::withMessages(['documento' => 'Só NF-e confirma estoque nesta fatia.']);
        }
        if ($doc->status === 'LANCADO') {
            throw ValidationException::withMessages(['documento' => 'Documento já confirmado (LANCADO).']);
        }
        if ($doc->status === 'IGNORADO') {
            throw ValidationException::withMessages(['documento' => 'Documento ignorado — reabra antes de confirmar.']);
        }

        $preview = $doc->preview ?? [];
        $emitente = $preview['emitente'] ?? null;
        $itens = $preview['itens'] ?? [];
        if (! is_array($emitente) || $itens === []) {
            throw ValidationException::withMessages(['documento' => 'Preview incompleto — reenvie o XML.']);
        }

        $dest = Cnpj::onlyDigits((string) ($doc->destinatario_cnpj ?? ''));
        $emp = Cnpj::onlyDigits($empresa->cnpj);
        if ($dest && $dest !== $emp && config('literp.stage') === 'production') {
            throw ValidationException::withMessages([
                'documento' => 'Destinatário diverge do CNPJ da empresa (ENTRADA_DEST_DIVERGENTE).',
            ]);
        }

        $flags = [];
        foreach ($opts['itens'] ?? [] as $row) {
            if (! isset($row['n_item'])) {
                continue;
            }
            $modo = isset($row['qcom_significa']) ? strtoupper(trim((string) $row['qcom_significa'])) : null;
            $flags[(int) $row['n_item']] = [
                'estoqueavel' => array_key_exists('estoqueavel', $row) ? (bool) $row['estoqueavel'] : null,
                'produto_id' => isset($row['produto_id']) && $row['produto_id'] !== '' && $row['produto_id'] !== null
                    ? (int) $row['produto_id']
                    : null,
                'modelo_id' => array_key_exists('modelo_id', $row)
                    ? (isset($row['modelo_id']) && $row['modelo_id'] !== '' && $row['modelo_id'] !== null
                        ? (int) $row['modelo_id']
                        : null)
                    : false,
                'modelo_novo' => array_key_exists('modelo_novo', $row)
                    ? (isset($row['modelo_novo']) && trim((string) $row['modelo_novo']) !== ''
                        ? trim((string) $row['modelo_novo'])
                        : null)
                    : false,
                'qcom_significa' => in_array($modo, ['ETIQUETAS', 'ROLOS'], true) ? $modo : null,
                'composicao' => isset($row['composicao']) && is_array($row['composicao']) ? $row['composicao'] : null,
                'volumes' => isset($row['volumes']) && is_array($row['volumes']) ? $row['volumes'] : null,
            ];
        }

        // Preferência: preparação prévia (cadastro sem estoque) quando humano não reenviou produto_id/modelo.
        $prepByItem = [];
        $prepModeloByItem = [];
        $prepItens = is_array($preview['preparacao']['itens'] ?? null) ? $preview['preparacao']['itens'] : [];
        foreach ($prepItens as $row) {
            if (isset($row['n_item'], $row['produto_id'])) {
                $prepByItem[(int) $row['n_item']] = (int) $row['produto_id'];
            }
            if (isset($row['n_item'], $row['modelo_id']) && $row['modelo_id']) {
                $prepModeloByItem[(int) $row['n_item']] = (int) $row['modelo_id'];
            }
        }

        return DB::transaction(function () use ($doc, $user, $emitente, $itens, $flags, $opts, $prepByItem, $prepModeloByItem) {
            $locked = DocumentoEntrada::query()->where('id', $doc->id)->lockForUpdate()->firstOrFail();
            if ($locked->status === 'LANCADO') {
                throw ValidationException::withMessages(['documento' => 'Documento já confirmado (LANCADO).']);
            }
            if ($locked->status === 'IGNORADO') {
                throw ValidationException::withMessages(['documento' => 'Documento ignorado.']);
            }

            $fornecedor = $this->parceiros->upsertFornecedorDoEmitente(
                $emitente,
                (bool) ($opts['sobrescrever_emitente'] ?? false),
            );

            $resultadoItens = [];
            $movimentos = [];
            /** @var array<int, int> $modeloSkuNesteDoc produto_id => modelo_id (default do SKU nesta NF) */
            $modeloSkuNesteDoc = [];

            foreach ($itens as $item) {
                $nItem = (int) ($item['n_item'] ?? 0);
                $estoqueavel = $flags[$nItem]['estoqueavel']
                    ?? (bool) ($item['estoqueavel_sugerido'] ?? true);
                $produtoId = $flags[$nItem]['produto_id']
                    ?? ($prepByItem[$nItem] ?? null);

                $resolved = $this->produtos->resolverDoItemXml(
                    $fornecedor,
                    $item,
                    $estoqueavel,
                    $produtoId,
                );
                $produto = $resolved['produto'];

                $modeloIdFlag = $flags[$nItem]['modelo_id'] ?? false;
                $modeloNovoFlag = $flags[$nItem]['modelo_novo'] ?? false;
                $modeloId = $modeloIdFlag === false
                    ? ($prepModeloByItem[$nItem] ?? null)
                    : $modeloIdFlag;
                $modeloNovo = $modeloNovoFlag === false ? null : $modeloNovoFlag;

                $modeloResolved = $this->modelos->resolver(
                    is_int($modeloId) ? $modeloId : null,
                    is_string($modeloNovo) ? $modeloNovo : null,
                );
                $modeloCriado = false;
                $modeloLinhaId = null;
                $modeloLinhaCodigo = null;
                $modeloLinhaNome = null;
                if ($modeloResolved !== null) {
                    $applied = $this->modelos->aplicarAoProdutoNaEntrada(
                        $produto,
                        $modeloResolved,
                        $modeloSkuNesteDoc,
                    );
                    $produto = $applied['produto'];
                    $modeloCriado = $modeloResolved['criado'];
                    $modeloLinhaId = (int) $modeloResolved['modelo']->id;
                    $modeloLinhaCodigo = $modeloResolved['modelo']->codigo;
                    $modeloLinhaNome = $modeloResolved['modelo']->nome;
                }

                $linha = [
                    'n_item' => $nItem,
                    'c_prod' => $item['c_prod'] ?? null,
                    'produto_id' => $produto->id,
                    'produto_codigo' => $produto->codigo,
                    'produto_criado' => $resolved['criado'],
                    'vinculado' => $resolved['vinculado'],
                    'estoqueavel' => $estoqueavel,
                    // Resultado por item — não ecoar default do SKU quando a linha não pediu modelo.
                    'modelo_id' => $modeloLinhaId,
                    'modelo_codigo' => $modeloLinhaCodigo,
                    'modelo_nome' => $modeloLinhaNome,
                    'modelo_criado' => $modeloCriado,
                    'movimento' => null,
                    'saldo' => null,
                ];

                if ($estoqueavel) {
                    $qCom = (string) ($item['q_com'] ?? '0');
                    $vProd = (string) ($item['v_prod'] ?? '0');

                    // Volumes (opcional): valida antes do MOV — falha não deixa saldo parcial.
                    $comp = $flags[$nItem]['composicao'] ?? null;
                    $volsIn = $flags[$nItem]['volumes'] ?? null;
                    $modo = $flags[$nItem]['qcom_significa'] ?? 'ETIQUETAS';
                    $qtdesIntVol = null;
                    $qtdeMov = $qCom;
                    $resolvedVol = null;

                    if ($comp !== null || $volsIn !== null) {
                        $resolvedVol = $this->volumes->resolverParaEntrada(
                            $produto,
                            $modo,
                            $qCom,
                            $comp,
                            $volsIn,
                            $nItem,
                        );
                        $qtdeMov = $resolvedVol['qtde_mov'];
                        $qtdesIntVol = $resolvedVol['qtdes_internas'];
                        // ADR_015: com rolos declarados o SKU é contado em etiquetas (UN).
                        $this->unidadeEtiqueta->normalizar($produto, $user, 'entrada '.$locked->codigo);
                        $linha['unidade'] = (string) $produto->unidade_interna;
                    } elseif ($modo === 'ROLOS') {
                        throw ValidationException::withMessages([
                            "itens.$nItem.composicao" => 'Modo ROLOS exige composição (ex.: 53 rolos × 1000 etiquetas).',
                        ]);
                    }

                    $custo = bccomp($qtdeMov, '0', 6) === 1 ? bcdiv($vProd, $qtdeMov, 6) : '0';

                    $mov = $this->estoque->entradaCompra(
                        $produto,
                        $qtdeMov,
                        $custo,
                        $locked->id,
                        $nItem,
                        $user,
                        'Entrada '.$locked->codigo.($resolvedVol ? ' · '.$resolvedVol['modo'] : ''),
                    );
                    $linha['movimento'] = [
                        'codigo' => $mov['movimento']->codigo,
                        'qtde' => (string) $mov['movimento']->qtde,
                        'custo_unitario' => (string) $mov['movimento']->custo_unitario,
                    ];
                    $linha['saldo'] = [
                        'qtde' => (string) $mov['saldo']->qtde,
                        'custo_medio' => (string) $mov['saldo']->custo_medio,
                    ];
                    $linha['qcom_significa'] = $resolvedVol['modo'] ?? 'ETIQUETAS';
                    $movimentos[] = $linha['movimento'];

                    if ($qtdesIntVol !== null) {
                        $criados = $this->volumes->criarNaEntrada(
                            $produto,
                            $mov['movimento'],
                            $qtdesIntVol,
                            $locked->id,
                            $nItem,
                            $user,
                            $modeloLinhaId,
                        );
                        $linha['volumes'] = array_map(static fn ($v) => [
                            'codigo' => $v->codigo,
                            'qtde' => (string) $v->qtde,
                            'status' => $v->status,
                            'modelo_id' => $v->modelo_id ? (int) $v->modelo_id : null,
                        ], $criados);
                        $linha['volumes_qtde'] = count($criados);
                    }
                }

                $resultadoItens[] = $linha;
            }

            $locked->status = 'LANCADO';
            $locked->parceiro_id = $fornecedor->id;
            $locked->confirmado_em = now();
            $locked->confirmado_by = $user->id;
            $preview = $locked->preview ?? [];
            $preview['confirmacao'] = [
                'fornecedor_id' => $fornecedor->id,
                'itens' => $resultadoItens,
            ];
            if (isset($preview['preparacao']) && is_array($preview['preparacao'])) {
                $preview['preparacao']['estoque_lancado'] = true;
            }
            $locked->preview = $preview;
            $locked->save();

            return [
                'documento' => $locked->fresh(),
                'fornecedor' => $fornecedor,
                'itens' => $resultadoItens,
                'movimentos' => $movimentos,
            ];
        });
    }
}
