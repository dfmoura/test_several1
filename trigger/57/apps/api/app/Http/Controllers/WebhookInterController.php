<?php

namespace App\Http\Controllers;

use App\Services\Checkout\CheckoutLinkService;
use App\Services\Licenca\LicencaCobrancaService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Webhook público Inter Bolepix — vendas (ADR-018) + licença (ADR-021).
 */
class WebhookInterController extends Controller
{
    public function __construct(
        private readonly CheckoutLinkService $checkout,
        private readonly LicencaCobrancaService $licenca,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = $request->header('x-inter-webhook-secret')
            ?? $request->header('X-Webhook-Secret')
            ?? $request->header('Authorization');

        if (is_string($secret) && str_starts_with(strtolower($secret), 'bearer ')) {
            $secret = trim(substr($secret, 7));
        }

        $payload = $request->all();
        $payload = is_array($payload) ? $payload : [];

        $out = $this->checkout->processarWebhookInter(
            $payload,
            is_string($secret) ? $secret : null,
        );

        if (($out['ok'] ?? false) === true) {
            return response()->json($out);
        }

        if (($out['motivo'] ?? '') === 'venda_nao_encontrada') {
            $licencaOut = DB::transaction(fn () => $this->licenca->processarWebhook($payload));
            if (($licencaOut['ok'] ?? false) === true) {
                return response()->json($licencaOut);
            }

            return response()->json([
                'ok' => false,
                'venda' => $out,
                'licenca' => $licencaOut,
            ]);
        }

        return response()->json($out);
    }
}
