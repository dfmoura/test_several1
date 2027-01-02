<?php

namespace App\Http\Controllers;

use App\Services\Consulta\FiscalCatalogService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class ConsultaFiscalController extends Controller
{
    public function __construct(
        private readonly FiscalCatalogService $catalog,
    ) {}

    public function ncm(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->catalog->searchNcm($v['q'] ?? null, (int) ($v['limit'] ?? 20)),
        ]);
    }

    public function cest(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'ncm' => ['nullable', 'string', 'max:8'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->catalog->searchCest(
                $v['q'] ?? null,
                $v['ncm'] ?? null,
                (int) ($v['limit'] ?? 20)
            ),
        ]);
    }

    public function csosn(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->catalog->searchCsosn($v['q'] ?? null, (int) ($v['limit'] ?? 20)),
        ]);
    }

    public function cfop(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'tipo' => ['nullable', 'string', 'in:ENTRADA,SAIDA,entrada,saida'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $tipo = isset($v['tipo']) ? strtoupper($v['tipo']) : null;

        return response()->json([
            'data' => $this->catalog->searchCfop($v['q'] ?? null, $tipo, (int) ($v['limit'] ?? 20)),
        ]);
    }

    public function cstIcms(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->catalog->searchCstIcms($v['q'] ?? null, (int) ($v['limit'] ?? 20)),
        ]);
    }

    public function cstPisCofins(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->catalog->searchCstPisCofins($v['q'] ?? null, (int) ($v['limit'] ?? 20)),
        ]);
    }

    public function cstCbs(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->catalog->searchCstCbs($v['q'] ?? null, (int) ($v['limit'] ?? 20)),
        ]);
    }

    public function cClassTrib(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'cst' => ['nullable', 'string', 'max:3'],
            'nfe' => ['nullable', 'boolean'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $somenteNfe = array_key_exists('nfe', $v) ? (bool) $v['nfe'] : null;

        return response()->json([
            'data' => $this->catalog->searchCClassTrib(
                $v['q'] ?? null,
                (int) ($v['limit'] ?? 20),
                $v['cst'] ?? null,
                $somenteNfe
            ),
        ]);
    }

    public function cstIpi(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'tipo' => ['nullable', 'string', 'in:ENTRADA,SAIDA,entrada,saida'],
            'modo' => ['nullable', 'string', 'in:tributado,nao_tributado'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        $tipo = isset($v['tipo']) ? strtoupper($v['tipo']) : null;

        return response()->json([
            'data' => $this->catalog->searchCstIpi(
                $v['q'] ?? null,
                (int) ($v['limit'] ?? 20),
                $tipo,
                $v['modo'] ?? null
            ),
        ]);
    }

    public function cEnqIpi(Request $request): JsonResponse
    {
        $v = $request->validate([
            'q' => ['nullable', 'string', 'max:120'],
            'cst_ipi' => ['nullable', 'string', 'max:2'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:40'],
        ]);

        return response()->json([
            'data' => $this->catalog->searchCEnqIpi(
                $v['q'] ?? null,
                (int) ($v['limit'] ?? 20),
                $v['cst_ipi'] ?? null
            ),
        ]);
    }

    public function origens(): JsonResponse
    {
        return response()->json(['data' => $this->catalog->origens()]);
    }
}
