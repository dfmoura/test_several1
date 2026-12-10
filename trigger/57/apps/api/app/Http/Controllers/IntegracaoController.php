<?php

namespace App\Http\Controllers;

use App\Services\Auditoria\AuditoriaService;
use App\Services\Frete\SuperFretePedidosExportService;
use App\Services\Integracao\IntegracaoCredencialService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Validation\Rule;

class IntegracaoController extends Controller
{
    public function __construct(
        private readonly IntegracaoCredencialService $integracoes,
        private readonly AuditoriaService $auditoria,
        private readonly SuperFretePedidosExportService $superfreteExport,
    ) {}

    public function show(): JsonResponse
    {
        return response()->json($this->integracoes->statusPublico());
    }

    /**
     * Download TXT dos pedidos SuperFrete da conta (listOrders) — só leitura remota.
     */
    public function exportarPedidosSuperfrete(Request $request): Response
    {
        $data = $request->validate([
            'status' => ['nullable', 'string', Rule::in([
                'pending', 'released', 'posted', 'delivered', 'canceled',
            ])],
            'q' => ['nullable', 'string', 'max:120'],
        ]);

        $export = $this->superfreteExport->exportarTxt([
            'status' => $data['status'] ?? null,
            'q' => $data['q'] ?? null,
        ]);

        $this->auditoria->registrar(
            'integracao.superfrete.exportar_pedidos',
            $request->user(),
            'integracao_credencial',
            after: [
                'total' => $export['total'],
                'status' => $data['status'] ?? null,
                'filename' => $export['filename'],
            ],
            request: $request,
        );

        return response($export['conteudo'], 200, [
            'Content-Type' => 'text/plain; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$export['filename'].'"',
            'X-Total-Count' => (string) $export['total'],
            'Cache-Control' => 'no-store',
        ]);
    }

    public function updateSuperfrete(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver' => ['required', 'string', Rule::in(IntegracaoCredencialService::DRIVERS)],
            'token_sandbox' => ['nullable', 'string', 'max:512'],
            'token_production' => ['nullable', 'string', 'max:512'],
            'implantado' => ['sometimes', 'boolean'],
        ]);

        $out = $this->integracoes->salvarSuperfrete($data, $request->user());

        $this->auditoria->registrar(
            'integracao.superfrete.salvar',
            $request->user(),
            'integracao_credencial',
            after: [
                'driver' => $out['driver'] ?? null,
                'implantado' => $out['implantado'] ?? null,
                'configurado' => $out['configurado'] ?? null,
                'has_token_sandbox' => $out['has_token_sandbox'] ?? null,
                'has_token_production' => $out['has_token_production'] ?? null,
            ],
            request: $request,
        );

        return response()->json(['superfrete' => $out]);
    }

    public function updateCobranca(Request $request): JsonResponse
    {
        $data = $request->validate([
            'driver' => ['required', 'string', Rule::in(IntegracaoCredencialService::DRIVERS)],
            'client_id' => ['nullable', 'string', 'max:255'],
            'client_secret' => ['nullable', 'string', 'max:512'],
            'conta_corrente' => ['nullable', 'string', 'max:32'],
            'cert_pem' => ['nullable', 'string', 'max:65535'],
            'key_pem' => ['nullable', 'string', 'max:65535'],
            'implantado' => ['sometimes', 'boolean'],
        ]);

        $out = $this->integracoes->salvarCobranca($data, $request->user());
        $this->auditoria->registrar(
            'integracao.cobranca.salvar',
            $request->user(),
            'integracao_credencial',
            after: [
                'driver' => $out['driver'] ?? null,
                'implantado' => $out['implantado'] ?? null,
                'configurado' => $out['configurado'] ?? null,
                'has_client_id' => $out['has_client_id'] ?? null,
                'has_client_secret' => $out['has_client_secret'] ?? null,
                'has_cert' => $out['has_cert'] ?? null,
                'has_key' => $out['has_key'] ?? null,
            ],
            request: $request,
        );

        return response()->json(['cobranca' => $out]);
    }
}
