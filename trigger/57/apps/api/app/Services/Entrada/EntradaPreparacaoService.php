<?php

namespace App\Services\Entrada;

use App\Models\DocumentoEntrada;
use App\Models\Parceiro;
use App\Models\User;
use App\Services\Parceiros\ParceiroService;
use App\Services\Produtos\ProdutoService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Cadastros pré-estoque (padrão 43 lite): fornecedor + SKU/de-para sem MOV.
 * Ignorar/reabrir espelha "sem interesse" do 43.
 */
final class EntradaPreparacaoService
{
    public function __construct(
        private readonly ParceiroService $parceiros,
        private readonly ProdutoService $produtos,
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
     * Cria/vincula SKUs + de-para sem MOV.
     *
     * @param  list<array{n_item:int, estoqueavel?:bool, produto_id?:int|null}>  $itensOpts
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
            ];
        }

        return DB::transaction(function () use ($doc, $fornecedor, $itens, $flags, $preview) {
            $resultado = [];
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

                $resultado[] = [
                    'n_item' => $nItem,
                    'c_prod' => $item['c_prod'] ?? null,
                    'produto_id' => $resolved['produto']->id,
                    'produto_codigo' => $resolved['produto']->codigo,
                    'produto_criado' => $resolved['criado'],
                    'vinculado' => $resolved['vinculado'],
                    'estoqueavel' => $estoqueavel,
                    'de_para_id' => $resolved['de_para']->id,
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
            ];
        }

        return [
            'fornecedor' => $fornecedor,
            'itens' => $outItens,
            'preparacao' => $preview['preparacao'] ?? null,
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
