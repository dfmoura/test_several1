<?php

namespace Tests\Feature;

use Illuminate\Foundation\Http\Middleware\ValidateCsrfToken;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Support\Facades\Config;
use Tests\TestCase;

/**
 * Guardas do diagnóstico pré-Lightsail (P0-03/13, P2-02) — sem alterar dados de lab.
 */
class DeployGuardsDiagnosticoTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware([
            ThrottleRequests::class,
            ValidateCsrfToken::class,
        ]);
    }

    public function test_webhook_inter_sem_secret_em_homolog_e_recusado(): void
    {
        Config::set('literp.stage', 'homolog');
        Config::set('literp.cobranca.driver', 'sandbox');
        Config::set('literp.cobranca.webhook_secret', '');

        $this->postJson('/api/v1/webhooks/bancarios/inter', [
            'codigoSolicitacao' => 'abc',
            'situacao' => 'RECEBIDO',
        ])->assertStatus(422)
            ->assertJsonValidationErrors(['webhook']);
    }

    public function test_webhook_inter_secret_invalido_e_recusado(): void
    {
        Config::set('literp.stage', 'homolog');
        Config::set('literp.cobranca.driver', 'sandbox');
        Config::set('literp.cobranca.webhook_secret', 'segredo-certo');

        $this->withHeaders(['X-Inter-Webhook-Secret' => 'errado'])
            ->postJson('/api/v1/webhooks/bancarios/inter', [
                'codigoSolicitacao' => 'abc',
                'situacao' => 'RECEBIDO',
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['webhook']);
    }

    public function test_simular_pagamento_publico_bloqueado_em_production(): void
    {
        Config::set('literp.stage', 'production');
        Config::set('literp.cobranca.driver', 'fake');

        $this->postJson('/api/v1/public/checkout/tokentokentokentoken12/simular-pagamento')
            ->assertStatus(422);
    }

    public function test_simular_pagamento_publico_bloqueado_com_driver_real(): void
    {
        Config::set('literp.stage', 'homolog');
        Config::set('literp.cobranca.driver', 'sandbox');

        $this->postJson('/api/v1/public/checkout/tokentokentokentoken12/simular-pagamento')
            ->assertStatus(422);
    }

    public function test_health_eco_correlation_e_anonimo(): void
    {
        $res = $this->withHeaders(['X-Request-Id' => 'diag-health-1'])
            ->getJson('/api/v1/health');

        $res->assertOk();
        $this->assertSame('diag-health-1', $res->headers->get('X-Request-Id'));
    }
}
