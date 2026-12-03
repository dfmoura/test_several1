<?php

namespace App\Http\Controllers;

use App\Services\Auditoria\AuditoriaService;
use App\Services\Dfe\DfeCaixaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class DfeCaixaController extends Controller
{
    public function __construct(
        private readonly DfeCaixaService $caixa,
        private readonly AuditoriaService $auditoria,
    ) {}

    public function status(): JsonResponse
    {
        return response()->json($this->caixa->status());
    }

    public function sync(Request $request): JsonResponse
    {
        $data = $request->validate([
            'modo' => ['nullable', 'string', 'in:delta,hidratar'],
        ]);
        $out = $this->caixa->enfileirarSync($data['modo'] ?? 'delta');

        $this->auditoria->registrar(
            'dfe.sync_enqueue',
            $request->user(),
            'dfe_sync',
            meta: ['modo' => $data['modo'] ?? 'delta', 'enfileirado' => $out['enfileirado']],
            request: $request,
        );

        return response()->json($out);
    }
}
