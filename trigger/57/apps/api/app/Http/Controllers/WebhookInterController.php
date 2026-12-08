<?php

namespace App\Http\Controllers;

use App\Services\Checkout\CheckoutLinkService;
use App\Services\Integracao\IntegracaoCredencialService;
use App\Services\Licenca\LicencaCobrancaService;
use App\Services\Licenca\LicencaInterIntegracaoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Webhook público Inter Bolepix — vendas (ADR-018) + licença (ADR-021).
 * Aceita INTER_WEBHOOK_SECRET (env) **ou** secret do cofre dono (licenca_integracao_inter).
 */
class WebhookInterController extends Controller
{
    public function __construct(
        private readonly CheckoutLinkService $checkout,
        private readonly LicencaCobrancaService $licenca,
        private readonly LicencaInterIntegracaoService $interDono,
        private readonly IntegracaoCredencialService $integracoes,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        $secret = $request->header('x-inter-webhook-secret')
            ?? $request->header('X-Webhook-Secret')
            ?? $request->header('Authorization');

        if (is_string($secret) && str_starts_with(strtolower($secret), 'bearer ')) {
            $secret = trim(substr($secret, 7));
        }

        $this->assertSegredoWebhook(is_string($secret) ? $secret : null);

        $payload = $request->all();
        $payload = is_array($payload) ? $payload : [];

        $out = $this->checkout->processarWebhookInter(
            $payload,
            is_string($secret) ? $secret : null,
            secretJaValidado: true,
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

    private function assertSegredoWebhook(?string $headerSecret): void
    {
        $vendas = trim((string) config('literp.cobranca.webhook_secret', ''));
        $dono = trim((string) ($this->interDono->plainWebhookSecret() ?? ''));
        $esperados = array_values(array_filter([$vendas, $dono], fn ($s) => $s !== ''));

        $stage = strtolower((string) config('literp.stage', 'local'));
        $driverVendas = $this->integracoes->driverCobranca();
        $driverLicenca = $this->licenca->driverEfetivo();
        $exige = $stage !== 'local'
            || $driverVendas !== 'fake'
            || $driverLicenca !== 'fake';

        if ($esperados === []) {
            if ($exige) {
                throw ValidationException::withMessages([
                    'webhook' => 'Webhook Inter sem secret: configure INTER_WEBHOOK_SECRET e/ou o secret do dono em Licença.',
                ]);
            }

            return;
        }

        if (! is_string($headerSecret) || $headerSecret === '') {
            throw ValidationException::withMessages([
                'webhook' => 'Secret do webhook Inter ausente.',
            ]);
        }

        foreach ($esperados as $esperado) {
            if (hash_equals($esperado, $headerSecret)) {
                return;
            }
        }

        throw ValidationException::withMessages([
            'webhook' => 'Secret do webhook Inter inválido.',
        ]);
    }
}
