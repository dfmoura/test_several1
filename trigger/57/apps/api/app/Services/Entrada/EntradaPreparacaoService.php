<?php

namespace App\Services\Entrada;

use App\Models\DocumentoEntrada;
use App\Models\Parceiro;
use App\Models\User;
use App\Services\Parceiros\ParceiroService;
use App\Services\Produtos\ModeloService;
use App\Services\Produtos\ProdutoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cadastros pré-estoque (padrão 43 lite): fornecedor + SKU/de-para sem MOV.
 * Ignorar/reabrir espelha "sem interesse" do 43.
 * Modelo comercial opcional (ADR_016) — select-or-create sem MOV.
 */
final class EntradaPreparacaoService
{
    public function __construct(
        private readonly ParceiroService $parceiros,
        private readonly ProdutoService $produtos,
        private readonly ModeloService $modelos,
    ) {}

    public function ignorar(DocumentoEntrada $doc, User $user): DocumentoEntrada
    {
        if ($doc->status === 'LANCADO') {
            throw ValidationException::withMessages([
                'status' => 'Não é possível ignorar documento já lançado no estoque.',
            ]);
        }
        if ($doc->status === 'IGNORADO') {
            return $doc;
        }
        if ($doc->status !== 'NA_CAIXA' && $doc->status !== 'EM_CONFERENCIA') {
            throw ValidationException::withMessages([
                'status' => 'Só documentos na caixa podem ser ignorados.',
            ]);
        }

        $doc->status = 'IGNORADO';
        $preview = is_array($doc->preview) ? $doc->preview : [];
        $preview['ignorado'] = [
            'em' => now()->toIso8601String(),
            'by' => $user->id,
        ];
        $doc->preview = $preview;
        $doc->save();

        return $doc->fresh() ?? $doc;
    }

    public function reabrir(DocumentoEntrada $doc, User $user): DocumentoEntrada
    {
        if ($doc->status !== 'IGNORADO') {
            throw ValidationException::withMessages([
                'status' => 'Só documentos ignorados podem voltar para a caixa.',
            ]);
        }

        $doc->status = 'NA_CAIXA';
        $preview = is_array($doc->preview) ? $doc->preview : [];
        $preview['reaberto'] = [
            'em' => now()->toIso8601String(),
            'by' => $user->id,
        ];
        unset($preview['ignorado']);
        $doc->preview = $preview;
        $doc->save();

        return $doc->fresh() ?? $doc;
    }

    /**
     * Upsert fornecedor do emitente sem lançar estoque.
     *
     * @return array{documento: DocumentoEntrada, fornecedor: Parceiro}
     */
    public function garantirFornecedor(DocumentoEntrada $doc, bool $sobrescrever = false): array
    {
        $this->assertPendente($doc);
        $preview = is_array($doc->preview) ? $doc->preview : [];
        $emitente = $preview['emitente'] ?? null;
        if (! is_array($emitente)) {
            throw ValidationException::withMessages([
                'documento' => 'Preview sem emitente — carregue o XML completo.',
            ]);
        }

        $fornecedor = $this->parceiros->upsertFornecedorDoEmitente($emitente, $sobrescrever);
        $doc->parceiro_id = $fornecedor->id;
        $preview['preparacao'] = array_merge(
            is_array($preview['preparacao'] ?? null) ? $preview['preparacao'] : [],
            [
                'fornecedor_id' => $fornecedor->id,
                'fornecedor_em' => now()->toIso8601String(),
            ],
        );
        $doc->preview = $preview;
        $doc->save();

        return [
            'documento' => $doc->fresh() ?? $doc,
            'fornecedor' => $fornecedor,
        ];
    }

    /**
     * Cria/vincula SKUs + de-para (+ modelo opcional) sem MOV.
     *
     * @param  list<array{n_item:int, estoqueavel?:bool, produto_id?:int|null, modelo_id?:int|null, modelo_novo?:string|null}>  $itensOpts
     * @return array{documento: DocumentoEntrada, fornecedor: Parceiro, itens: list<array<string, mixed>>}
     */
    public function prepararItens(DocumentoEntrada $doc, array $itensOpts = [], bool $sobrescreverEmitente = false): array
    {
        $this->assertPendente($doc);
        $garantido = $this->garantirFornecedor($doc, $sobrescreverEmitente);
        $doc = $garantido['documento'];
        $fornecedor = $garantido['fornecedor'];

        $preview = is_array($doc->preview) ? $doc->preview : [];
        $itens = is_array($preview['itens'] ?? null) ? $preview['itens'] : [];
        if ($itens === []) {
            throw ValidationException::withMessages([
                'documento' => 'Sem itens no preview — busque o XML completo antes.',
            ]);
        }

        $flags = [];
        foreach ($itensOpts as $row) {
            if (! isset($row['n_item'])) {
                continue;
            }
            $flags[(int) $row['n_item']] = [
                'estoqueavel' => array_key_exists('estoqueavel', $row) ? (bool) $row['estoqueavel'] : null,
                'produto_id' => isset($row['produto_id']) && $row['produto_id'] !== '' && $row['produto_id'] !== null
                    ? (int) $row['produto_id']
                    : null,
                'modelo_id' => isset($row['modelo_id']) && $row['modelo_id'] !== '' && $row['modelo_id'] !== null
                    ? (int) $row['modelo_id']
                    : null,
                'modelo_novo' => isset($row['modelo_novo']) && trim((string) $row['modelo_novo']) !== ''
                    ? trim((string) $row['modelo_novo'])
                    : null,
            ];
        }

        return DB::transaction(function () use ($doc, $fornecedor, $itens, $flags, $preview) {
            $resultado = [];
            /** @var array<int, int> $modeloSkuNesteDoc produto_id => modelo_id (default do SKU nesta NF) */
            $modeloSkuNesteDoc = [];
            foreach ($itens as $item) {
                $nItem = (int) ($item['n_item'] ?? 0);
                $estoqueavel = $flags[$nItem]['estoqueavel']
                    ?? (bool) ($item['estoqueavel_sugerido'] ?? true);
                $produtoId = $flags[$nItem]['produto_id'] ?? null;

                $resolved = $this->produtos->resolverDoItemXml(
                    $fornecedor,
                    $item,
                    $estoqueavel,
                    $produtoId,
                );
                $produto = $resolved['produto'];

                $modeloOut = $this->aplicarModeloItem(
                    $produto,
                    $flags[$nItem]['modelo_id'] ?? null,
                    $flags[$nItem]['modelo_novo'] ?? null,
                    $modeloSkuNesteDoc,
                );
                if ($modeloOut['produto']) {
                    $produto = $modeloOut['produto'];
                }

                $resultado[] = [
                    'n_item' => $nItem,
                    'c_prod' => $item['c_prod'] ?? null,
                    'produto_id' => $produto->id,
                    'produto_codigo' => $produto->codigo,
                    'produto_criado' => $resolved['criado'],
                    'vinculado' => $resolved['vinculado'],
                    'estoqueavel' => $estoqueavel,
                    'de_para_id' => $resolved['de_para']->id,
                    'modelo_id' => $modeloOut['modelo_id'],
                    'modelo_codigo' => $modeloOut['modelo_codigo'],
                    'modelo_nome' => $modeloOut['modelo_nome'],
                    'modelo_criado' => $modeloOut['modelo_criado'],
                ];
            }

            $preview['preparacao'] = array_merge(
                is_array($preview['preparacao'] ?? null) ? $preview['preparacao'] : [],
                [
                    'fornecedor_id' => $fornecedor->id,
                    'itens' => $resultado,
                    'itens_em' => now()->toIso8601String(),
                    'estoque_lancado' => false,
                ],
            );
            $preview['estoque'] = [
                'auto' => false,
                'mensagem' => 'Cadastros prontos — confirme para lançar estoque.',
            ];
            $doc->preview = $preview;
            $doc->parceiro_id = $fornecedor->id;
            $doc->save();

            return [
                'documento' => $doc->fresh() ?? $doc,
                'fornecedor' => $fornecedor,
                'itens' => $resultado,
            ];
        });
    }

    /**
     * Enrichment para UI de conferência (sem side-effect).
     *
     * @return array{fornecedor: ?array{id:int, codigo:string, nome:string, documento:string}, itens: list<array<string, mixed>>}
     */
    public function conferencia(DocumentoEntrada $doc): array
    {
        $preview = is_array($doc->preview) ? $doc->preview : [];
        $itens = is_array($preview['itens'] ?? null) ? $preview['itens'] : [];
        $fornecedor = null;
        if ($doc->parceiro_id) {
            try {
                $par = $this->parceiros->obterFornecedor((int) $doc->parceiro_id);
                $fornecedor = [
                    'id' => $par->id,
                    'codigo' => $par->codigo,
                    'nome' => $par->nome,
                    'documento' => $par->documento,
                ];
            } catch (\Throwable) {
                $fornecedor = null;
            }
        }
        if (! $fornecedor) {
            $docEmit = trim((string) ($doc->emitente_cnpj ?? ''));
            if ($docEmit !== '') {
                $lista = $this->parceiros->listarFornecedores(200);
                $hit = $lista->first(function ($p) use ($docEmit) {
                    return preg_replace('/\D/', '', (string) $p->documento) === preg_replace('/\D/', '', $docEmit);
                });
                if ($hit) {
                    $fornecedor = [
                        'id' => $hit->id,
                        'codigo' => $hit->codigo,
                        'nome' => $hit->nome,
                        'documento' => $hit->documento,
                    ];
                }
            }
        }

        $parModel = $fornecedor
            ? Parceiro::query()->find($fornecedor['id'])
            : null;

        $prepItens = [];
        $prep = is_array($preview['preparacao']['itens'] ?? null) ? $preview['preparacao']['itens'] : [];
        foreach ($prep as $row) {
            if (isset($row['n_item'])) {
                $prepItens[(int) $row['n_item']] = $row;
            }
        }

        $outItens = [];
        foreach ($itens as $item) {
            $nItem = (int) ($item['n_item'] ?? 0);
            $sug = $this->produtos->sugerirParaItem($parModel, $item);
            $prepRow = $prepItens[$nItem] ?? null;
            // Prep por n_item é a fonte de verdade do modelo na NF (mesmo cProd / mesmo SKU).
            // null explícito na prep NÃO cai no default do SKU (evita “vazar” modelo entre linhas).
            $prepTemModelo = is_array($prepRow) && array_key_exists('modelo_id', $prepRow);
            $modeloIdConf = $prepTemModelo
                ? ($prepRow['modelo_id'] !== null && $prepRow['modelo_id'] !== ''
                    ? (int) $prepRow['modelo_id']
                    : null)
                : ($sug['de_para']['modelo_id'] ?? null);
            $modeloSugerido = null;
            if ($modeloIdConf !== null) {
                if ($prepTemModelo && ($prepRow['modelo_id'] ?? null)) {
                    $modeloSugerido = [
                        'id' => $modeloIdConf,
                        'codigo' => $prepRow['modelo_codigo'] ?? null,
                        'nome' => $prepRow['modelo_nome'] ?? null,
                    ];
                } elseif (isset($sug['de_para']['modelo_id'])) {
                    $modeloSugerido = [
                        'id' => (int) $sug['de_para']['modelo_id'],
                        'codigo' => $sug['de_para']['modelo_codigo'] ?? null,
                        'nome' => $sug['de_para']['modelo_nome'] ?? null,
                    ];
                }
            }
            $outItens[] = [
                'n_item' => $nItem,
                'c_prod' => $item['c_prod'] ?? null,
                'x_prod' => $item['x_prod'] ?? null,
                'ncm' => $item['ncm'] ?? null,
                'estoqueavel_sugerido' => (bool) ($item['estoqueavel_sugerido'] ?? true),
                'de_para' => $sug['de_para'],
                'candidatos' => $sug['candidatos'],
                'preparado' => $prepRow,
                'produto_sugerido_id' => $prepRow['produto_id']
                    ?? ($sug['de_para']['produto_id'] ?? null),
                'modelo_sugerido_id' => $modeloIdConf,
                'modelo_sugerido' => $modeloSugerido,
                'modelo_da_preparacao' => $prepTemModelo,
            ];
        }

        return [
            'fornecedor' => $fornecedor,
            'itens' => $outItens,
            'preparacao' => $preview['preparacao'] ?? null,
        ];
    }

    /**
     * @param  array<int, int>  $modeloSkuNesteDoc
     * @return array{produto: ?\App\Models\Produto, modelo_id: ?int, modelo_codigo: ?string, modelo_nome: ?string, modelo_criado: bool}
     */
    private function aplicarModeloItem(
        \App\Models\Produto $produto,
        ?int $modeloId,
        ?string $modeloNovo,
        array &$modeloSkuNesteDoc,
    ): array {
        $resolved = $this->modelos->resolver($modeloId, $modeloNovo);
        if ($resolved === null) {
            // Sem payload nesta linha: não ecoar produtos.modelo_id (evita vazar para outros n_item).
            return [
                'produto' => null,
                'modelo_id' => null,
                'modelo_codigo' => null,
                'modelo_nome' => null,
                'modelo_criado' => false,
            ];
        }

        $applied = $this->modelos->aplicarAoProdutoNaEntrada($produto, $resolved, $modeloSkuNesteDoc);
        $modelo = $resolved['modelo'];

        return [
            'produto' => $applied['produto'],
            'modelo_id' => $modelo->id,
            'modelo_codigo' => $modelo->codigo,
            'modelo_nome' => $modelo->nome,
            'modelo_criado' => $resolved['criado'],
        ];
    }

    private function assertPendente(DocumentoEntrada $doc): void
    {
        if ($doc->status === 'LANCADO') {
            throw ValidationException::withMessages(['status' => 'Documento já lançado.']);
        }
        if ($doc->status === 'IGNORADO') {
            throw ValidationException::withMessages(['status' => 'Documento ignorado — reabra antes.']);
        }
        if ($doc->tipo !== 'NFE') {
            throw ValidationException::withMessages(['documento' => 'Só NF-e nesta fatia.']);
        }
    }
}
