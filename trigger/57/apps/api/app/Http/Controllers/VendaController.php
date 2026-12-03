<?php

namespace App\Http\Controllers;

use App\Models\Venda;
use App\Services\Estoque\EstoqueVolumeService;
use App\Services\Vendas\VendaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class VendaController extends Controller
{
    public function __construct(
        private readonly VendaService $vendas,
        private readonly EstoqueVolumeService $volumesSvc,
    ) {}

    public function index(): JsonResponse
    {
        $list = $this->vendas->listar();

        return response()->json([
            'vendas' => array_map(fn (Venda $v) => $this->toOut($v), $list),
        ]);
    }

    public function show(int $id): JsonResponse
    {
        return response()->json($this->toOut($this->vendas->obter($id)));
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'parceiro_id' => ['required', 'integer', 'exists:parceiros,id'],
            'observacao' => ['nullable', 'string', 'max:500'],
            'n_caixas' => ['nullable', 'integer', 'min:0'],
            'rolos_por_caixa' => ['nullable', 'integer', 'min:1'],
            'especie_volume' => ['nullable', 'string', 'max:30'],
            'itens' => ['required', 'array', 'min:1'],
            'itens.*.produto_id' => ['required', 'integer', 'exists:produtos,id'],
            'itens.*.qtde' => ['nullable', 'numeric'],
            'itens.*.preco_unitario' => ['required', 'numeric'],
            'itens.*.volume_ids' => ['sometimes', 'array'],
            'itens.*.volume_ids.*' => ['integer', 'min:1'],
        ]);

        $venda = $this->vendas->criar($data, $request->user());

        return response()->json($this->toOut($venda), 201);
    }

    public function update(Request $request, int $id): JsonResponse
    {
        $data = $request->validate([
            'parceiro_id' => ['sometimes', 'integer', 'exists:parceiros,id'],
            'observacao' => ['nullable', 'string', 'max:500'],
            'n_caixas' => ['nullable', 'integer', 'min:0'],
            'rolos_por_caixa' => ['nullable', 'integer', 'min:1'],
            'especie_volume' => ['nullable', 'string', 'max:30'],
            'itens' => ['sometimes', 'array', 'min:1'],
            'itens.*.produto_id' => ['required_with:itens', 'integer', 'exists:produtos,id'],
            'itens.*.qtde' => ['nullable', 'numeric'],
            'itens.*.preco_unitario' => ['required_with:itens', 'numeric'],
            'itens.*.volume_ids' => ['sometimes', 'array'],
            'itens.*.volume_ids.*' => ['integer', 'min:1'],
        ]);

        $venda = $this->vendas->atualizar($this->vendas->obter($id), $data);

        return response()->json($this->toOut($venda));
    }

    public function confirmar(Request $request, int $id): JsonResponse
    {
        $venda = $this->vendas->confirmar($this->vendas->obter($id), $request->user());

        return response()->json($this->toOut($venda));
    }

    public function cancelar(Request $request, int $id): JsonResponse
    {
        $venda = $this->vendas->cancelar($this->vendas->obter($id), $request->user());

        return response()->json($this->toOut($venda));
    }

    /**
     * @return array<string, mixed>
     */
    private function toOut(Venda $v): array
    {
        $nRolos = 0;
        $itens = $v->itens->map(function ($i) use (&$nRolos) {
            $vols = $i->volumesVinculo->map(fn ($link) => [
                'id' => $link->estoque_volume_id,
                'codigo' => $link->volume?->codigo,
                'qtde' => (string) ($link->volume?->qtde ?? $link->qtde),
                'status' => $link->volume?->status,
            ])->values()->all();
            $nRolos += count($vols);
            $texto = $vols !== []
                ? $this->volumesSvc->textoComposicao(
                    $i->volumesVinculo->map(fn ($l) => $l->volume)->filter()
                )
                : null;

            return [
                'n_item' => $i->n_item,
                'produto_id' => $i->produto_id,
                'produto_codigo' => $i->produto?->codigo,
                'descricao' => $i->produto?->descricao,
                'unidade' => $i->produto?->unidade_interna,
                'qtde' => (string) $i->qtde,
                'preco_unitario' => (string) $i->preco_unitario,
                'total' => (string) $i->total,
                'volumes' => $vols,
                'volumes_qtde' => count($vols),
                'composicao_texto' => $texto,
            ];
        })->values()->all();

        return [
            'id' => $v->id,
            'codigo' => $v->codigo,
            'status' => $v->status,
            'total' => (string) $v->total,
            'observacao' => $v->observacao,
            'n_caixas' => $v->n_caixas,
            'rolos_por_caixa' => $v->rolos_por_caixa,
            'especie_volume' => $v->especie_volume ?: ($nRolos > 0 ? 'CAIXA' : null),
            'n_rolos' => $nRolos,
            'parceiro_id' => $v->parceiro_id,
            'cliente' => $v->cliente ? [
                'id' => $v->cliente->id,
                'codigo' => $v->cliente->codigo,
                'nome' => $v->cliente->nome,
                'documento' => $v->cliente->documento,
            ] : null,
            'itens' => $itens,
            'confirmado_em' => $v->confirmado_em?->toIso8601String(),
            'cancelado_em' => $v->cancelado_em?->toIso8601String(),
            'created_at' => $v->created_at?->toIso8601String(),
            'avisos' => [
                'estoque' => 'Confirmar valida saldo e reserva rolos (se houver). Baixa de estoque/volumes só na NF-e oficial (ADR-008/009).',
            ],
        ];
    }
}
