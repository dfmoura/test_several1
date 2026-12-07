<?php

namespace App\Http\Controllers;

use App\Services\Auditoria\AuditoriaService;
use App\Services\Produtos\ProdutoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ProdutoController extends Controller
{
    public function __construct(
        private readonly ProdutoService $produtos,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $somenteAtivos = $request->boolean('ativos');
        $list = $this->produtos->listar($somenteAtivos);

        return response()->json([
            'produtos' => $list->map(fn ($p) => $this->toOut($p)),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->toOut($this->produtos->obter($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate($this->rules());
        $produto = $this->produtos->criar($data);

        $this->auditoria->registrar(
            'produto.criar',
            $request->user(),
            'produto',
            $produto->id,
            after: ['codigo' => $produto->codigo, 'descricao' => $produto->descricao],
            request: $request,
        );

        return response()->json($this->toOut($produto), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $produto = $this->produtos->obter($id);
        $data = $request->validate($this->rules(true));

        $before = ['descricao' => $produto->descricao, 'ativo' => $produto->ativo];
        $produto = $this->produtos->atualizar($produto, $data);

        $this->auditoria->registrar(
            'produto.atualizar',
            $request->user(),
            'produto',
            $produto->id,
            before: $before,
            after: ['descricao' => $produto->descricao, 'ativo' => $produto->ativo],
            request: $request,
        );

        return response()->json($this->toOut($produto));
    }

    /**
     * @return array<string, list<string>>
     */
    private function rules(bool $update = false): array
    {
        $desc = $update
            ? ['sometimes', 'required', 'string', 'max:255']
            : ['required', 'string', 'max:255'];

        return [
            'descricao' => $desc,
            'ncm' => ['nullable', 'string', 'max:10'],
            'cest' => ['nullable', 'string', 'max:10'],
            'unidade_comercial' => ['nullable', 'string', 'max:10'],
            'unidade_interna' => ['nullable', 'string', 'max:10'],
            'fator_conversao' => ['nullable', 'numeric', 'gt:0'],
            'origem' => ['nullable', 'integer', 'min:0', 'max:8'],
            'gtin' => ['nullable', 'string', 'max:14'],
            'cfop_saida_padrao' => ['nullable', 'string', 'max:8'],
            'csosn' => ['nullable', 'string', 'max:8'],
            'cst_icms' => ['nullable', 'string', 'max:8'],
            'cst_pis' => ['nullable', 'string', 'max:8'],
            'cst_cofins' => ['nullable', 'string', 'max:8'],
            'aliquota_icms' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'aliquota_pis' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'aliquota_cofins' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'cst_cbs' => ['nullable', 'string', 'max:8'],
            'cclass_trib' => ['nullable', 'string', 'max:16'],
            'aliquota_cbs' => ['nullable', 'numeric', 'min:0', 'max:100'],
            'modelo_id' => ['nullable', 'integer', 'min:1'],
            'estoqueavel' => ['nullable', 'boolean'],
            'ativo' => ['nullable', 'boolean'],
        ];
    }

    /**
     * @param  \App\Models\Produto  $p
     * @return array<string, mixed>
     */
    private function toOut($p): array
    {
        return [
            'id' => $p->id,
            'codigo' => $p->codigo,
            'descricao' => $p->descricao,
            'modelo_id' => $p->modelo_id ? (int) $p->modelo_id : null,
            'modelo' => $p->relationLoaded('modelo') && $p->modelo
                ? [
                    'id' => $p->modelo->id,
                    'codigo' => $p->modelo->codigo,
                    'nome' => $p->modelo->nome,
                ]
                : null,
            'ncm' => $p->ncm,
            'cest' => $p->cest,
            'unidade_comercial' => $p->unidade_comercial,
            'unidade_interna' => $p->unidade_interna,
            'fator_conversao' => (string) $p->fator_conversao,
            'origem' => $p->origem,
            'gtin' => $p->gtin,
            'cfop_saida_padrao' => $p->cfop_saida_padrao,
            'csosn' => $p->csosn,
            'cst_icms' => $p->cst_icms,
            'cst_pis' => $p->cst_pis,
            'cst_cofins' => $p->cst_cofins,
            'aliquota_icms' => $p->aliquota_icms !== null ? (string) $p->aliquota_icms : null,
            'aliquota_pis' => $p->aliquota_pis !== null ? (string) $p->aliquota_pis : null,
            'aliquota_cofins' => $p->aliquota_cofins !== null ? (string) $p->aliquota_cofins : null,
            'cst_cbs' => $p->cst_cbs,
            'cclass_trib' => $p->cclass_trib,
            'aliquota_cbs' => $p->aliquota_cbs !== null ? (string) $p->aliquota_cbs : null,
            'estoqueavel' => (bool) $p->estoqueavel,
            'ativo' => (bool) $p->ativo,
            'saldo' => $p->relationLoaded('saldo') && $p->saldo
                ? [
                    'qtde' => (string) $p->saldo->qtde,
                    'custo_medio' => (string) $p->saldo->custo_medio,
                ]
                : null,
        ];
    }
}
