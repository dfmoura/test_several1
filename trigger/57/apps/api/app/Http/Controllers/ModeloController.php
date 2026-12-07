<?php

namespace App\Http\Controllers;

use App\Services\Auditoria\AuditoriaService;
use App\Services\Produtos\ModeloService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ModeloController extends Controller
{
    public function __construct(
        private readonly ModeloService $modelos,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function index(Request $request): JsonResponse
    {
        $somenteAtivos = $request->boolean('ativos', true);
        $list = $this->modelos->listar($somenteAtivos);

        return response()->json([
            'modelos' => $list->map(fn ($m) => $this->toOut($m)),
        ]);
    }

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate([
            'nome' => ['required', 'string', 'max:255'],
            'ativo' => ['nullable', 'boolean'],
        ]);
        $modelo = $this->modelos->criar($data);

        $this->auditoria->registrar(
            'modelo.criar',
            $request->user(),
            'modelo',
            $modelo->id,
            after: ['codigo' => $modelo->codigo, 'nome' => $modelo->nome],
            request: $request,
        );

        return response()->json($this->toOut($modelo), 201);
    }

    /**
     * @param  \App\Models\Modelo  $m
     * @return array<string, mixed>
     */
    private function toOut($m): array
    {
        return [
            'id' => $m->id,
            'codigo' => $m->codigo,
            'nome' => $m->nome,
            'ativo' => (bool) $m->ativo,
        ];
    }
}
