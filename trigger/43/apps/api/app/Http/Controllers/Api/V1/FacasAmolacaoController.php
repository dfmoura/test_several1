<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Services\Comercial\FacaAmolacaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class FacasAmolacaoController extends Controller
{
    public function __construct(private readonly FacaAmolacaoService $amolacoes) {}

    public function index(Request $request): JsonResponse
    {
        $this->authorizeLer($request);

        $validated = $request->validate([
            'situacao' => ['nullable', 'string', 'max:20'],
            'mapa_faca_id' => ['nullable', 'integer', 'min:1'],
            'abertas' => ['nullable', 'boolean'],
        ]);
        if ($request->has('abertas')) {
            $validated['abertas'] = filter_var($request->query('abertas'), FILTER_VALIDATE_BOOLEAN, FILTER_NULL_ON_FAILURE);
        }

        return response()->json($this->amolacoes->list($validated));
    }

    public function candidatos(Request $request): JsonResponse
    {
        $this->authorizeLer($request);
        $validated = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        return response()->json(['data' => $this->amolacoes->candidatos($validated['q'] ?? null)]);
    }

    public function show(Request $request, int $amolacao): JsonResponse
    {
        $this->authorizeLer($request);

        return response()->json(['data' => $this->amolacoes->find($amolacao)]);
    }

    public function store(Request $request): JsonResponse
    {
        $this->authorizeEscrever($request);
        $data = $request->validate([
            'mapa_faca_ids' => ['required', 'array', 'min:1'],
            'mapa_faca_ids.*' => ['integer', 'min:1'],
            'prestador' => ['required', 'string', 'max:160'],
            'os_prestador' => ['nullable', 'string', 'max:40'],
            'remessa_nf_numero' => ['nullable', 'string', 'max:40'],
            'enviado_em' => ['nullable', 'date'],
            'previsao_retorno' => ['nullable', 'date'],
            'obs' => ['nullable', 'string', 'max:500'],
        ]);

        return response()->json(['data' => $this->amolacoes->enviar($data)], 201);
    }

    public function retornar(Request $request, int $amolacao): JsonResponse
    {
        $this->authorizeEscrever($request);
        $data = $request->validate([
            'retornado_em' => ['nullable', 'date'],
        ]);

        return response()->json(['data' => $this->amolacoes->retornar($amolacao, $data['retornado_em'] ?? null)]);
    }

    public function cancelar(Request $request, int $amolacao): JsonResponse
    {
        $this->authorizeEscrever($request);

        return response()->json(['data' => $this->amolacoes->cancelar($amolacao)]);
    }

    public function vincularNfse(Request $request, int $amolacao): JsonResponse
    {
        $this->authorizeEscrever($request);
        $data = $request->validate([
            'nfse_tomada_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $this->amolacoes->vincularNfse($amolacao, (int) $data['nfse_tomada_id'])]);
    }

    public function desvincularNfse(Request $request, int $amolacao): JsonResponse
    {
        $this->authorizeEscrever($request);

        return response()->json(['data' => $this->amolacoes->desvincularNfse($amolacao)]);
    }

    public function vincularRetorno(Request $request, int $amolacao): JsonResponse
    {
        $this->authorizeEscrever($request);
        $data = $request->validate([
            'dfe_documento_id' => ['required', 'integer', 'min:1'],
        ]);

        return response()->json(['data' => $this->amolacoes->vincularRetorno($amolacao, (int) $data['dfe_documento_id'])]);
    }

    public function desvincularRetorno(Request $request, int $amolacao): JsonResponse
    {
        $this->authorizeEscrever($request);

        return response()->json(['data' => $this->amolacoes->desvincularRetorno($amolacao)]);
    }

    private function authorizeLer(Request $request): void
    {
        if (! $request->user()?->can('orcamento.ler')) {
            abort(403, 'Permissão orcamento.ler necessária.');
        }
    }

    private function authorizeEscrever(Request $request): void
    {
        if (! $request->user()?->can('orcamento.escrever')) {
            abort(403, 'Permissão orcamento.escrever necessária.');
        }
    }
}
