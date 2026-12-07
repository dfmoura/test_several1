<?php

namespace App\Http\Controllers;

use App\Services\Checkout\CheckoutLinkService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Webhook público Inter Bolepix (ADR-018) — espelho trigger/43.
 */
class WebhookInterController extends Controller
{
    public function __construct(private readonly CheckoutLinkService $checkout) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = $request->header('x-inter-webhook-secret')
            ?? $request->header('X-Webhook-Secret')
            ?? $request->header('Authorization');

        if (is_string($secret) && str_starts_with(strtolower($secret), 'bearer ')) {
            $secret = trim(substr($secret, 7));
        }

        $payload = $request->all();
        $out = $this->checkout->processarWebhookInter(
            is_array($payload) ? $payload : [],
            is_string($secret) ? $secret : null,
        );

        return response()->json($out);
    }
}
