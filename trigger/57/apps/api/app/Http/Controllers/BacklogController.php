<?php

namespace App\Http\Controllers;

use App\Services\Backlog\BacklogSerieService;
use App\Services\Backlog\BacklogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Consulta do backlog — escrita só por comando Artisan (ADR-031). */
class BacklogController extends Controller
{
    public function __construct(
        private readonly BacklogService $backlog,
        private readonly BacklogSerieService $serie,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'situacao' => ['nullable', 'string', Rule::in(['abertos', 'concluidos', 'todos'])],
        ]);

        $situacao = $filtros['situacao'] ?? 'todos';
        if ($situacao === 'todos') {
            $situacao = null;
        }

        $itens = $this->backlog->listar($filtros['q'] ?? null, $situacao);
        $abertos = 0;
        $concluidos = 0;
        foreach ($itens as $item) {
            if (($item['situacao'] ?? '') === 'CONCLUIDO') {
                $concluidos++;
            } else {
                $abertos++;
            }
        }

        return response()->json([
            'itens' => $itens,
            'resumo' => [
                'total' => count($itens),
                'abertos' => $abertos,
                'concluidos' => $concluidos,
            ],
        ]);
    }

    public function serie(Request $request): JsonResponse
    {
        $filtros = $request->validate([
            'de' => ['nullable', 'date_format:Y-m-d'],
            'ate' => ['nullable', 'date_format:Y-m-d'],
            'agrupar' => ['nullable', 'in:diario,mensal,quadrimestral,ano'],
        ]);

        return response()->json($this->serie->serie($filtros));
    }
}
