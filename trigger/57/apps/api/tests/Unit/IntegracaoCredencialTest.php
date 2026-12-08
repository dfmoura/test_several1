<?php

namespace Tests\Unit;

use App\Models\User;
use App\Services\Integracao\IntegracaoCredencialService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * BL-043 — cofre Integrações (write-only + fallback .env + metadados).
 */
class IntegracaoCredencialTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config([
            'literp.frete.driver' => 'sandbox',
            'literp.frete.token' => 'env-token-sandbox-xyz',
            'literp.cobranca.driver' => 'fake',
            'literp.cobranca.client_id' => '',
            'literp.cobranca.client_secret' => '',
            'literp.cobranca.cert_path' => '',
            'literp.cobranca.key_path' => '',
        ]);
    }

    public function test_status_sem_cofre_usa_env_e_nao_implantado(): void
    {
        $svc = app(IntegracaoCredencialService::class);
        $st = $svc->statusPublico();

        $this->assertSame('sandbox', $st['superfrete']['driver']);
        $this->assertFalse($st['superfrete']['implantado']);
        $this->assertTrue($st['superfrete']['configurado']);
        $this->assertSame('env', $st['superfrete']['fonte']);
        $this->assertNull($st['superfrete']['token_sandbox_hint']); // hint só do cofre

        $this->assertSame('fake', $st['cobranca']['driver']);
        $this->assertFalse($st['cobranca']['implantado']);
        $this->assertTrue($st['cobranca']['configurado']);
    }

    public function test_salvar_superfrete_cofre_write_only_e_sem_vazar_token(): void
    {
        $user = User::factory()->create();
        $svc = app(IntegracaoCredencialService::class);

        $meta = $svc->salvarSuperfrete([
            'driver' => 'sandbox',
            'token_sandbox' => 'cofre-token-sandbox-abcd',
            'token_production' => 'cofre-token-prod-9999',
            'implantado' => false,
        ], $user);

        $this->assertSame('cofre', $meta['fonte']);
        $this->assertTrue($meta['has_token_sandbox']);
        $this->assertTrue($meta['has_token_production']);
        $this->assertSame('…abcd', $meta['token_sandbox_hint']);
        $this->assertSame('cofre-token-sandbox-abcd', $svc->tokenSuperfrete());
        $this->assertStringNotContainsString('cofre-token-sandbox-abcd', json_encode($meta));

        // Empty = keep
        $meta2 = $svc->salvarSuperfrete([
            'driver' => 'sandbox',
            'token_sandbox' => '',
            'implantado' => true,
        ], $user);
        $this->assertTrue($meta2['implantado']);
        $this->assertSame('cofre-token-sandbox-abcd', $svc->tokenSuperfrete());
    }

    public function test_production_sem_token_falha(): void
    {
        $user = User::factory()->create();
        config(['literp.frete.token' => '']);
        $svc = app(IntegracaoCredencialService::class);

        $this->expectException(ValidationException::class);
        $svc->salvarSuperfrete([
            'driver' => 'production',
            'implantado' => false,
        ], $user);
    }

    public function test_cobranca_fake_sem_credencial_ok(): void
    {
        $user = User::factory()->create();
        $svc = app(IntegracaoCredencialService::class);
        $meta = $svc->salvarCobranca([
            'driver' => 'fake',
            'implantado' => false,
        ], $user);

        $this->assertSame('fake', $meta['driver']);
        $this->assertTrue($meta['configurado']);
        $this->assertFalse($meta['implantado']);
    }

    public function test_cobranca_rejeita_client_id_igual_ao_inter_plataforma(): void
    {
        $user = User::factory()->create();
        $donoId = 'plataforma-inter-client-id-xyz';
        app(\App\Services\Licenca\LicencaInterIntegracaoService::class)->salvar([
            'client_id' => $donoId,
            'client_secret' => 'sec-plataforma',
            'ambiente' => 'PROD',
            'ativo' => true,
        ]);

        $svc = app(IntegracaoCredencialService::class);
        $this->expectException(ValidationException::class);
        $svc->salvarCobranca([
            'driver' => 'production',
            'client_id' => $donoId,
            'client_secret' => 'sec-empresa',
            'cert_pem' => "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----",
            'key_pem' => "-----BEGIN PRIVATE KEY-----\nMIIB\n-----END PRIVATE KEY-----",
            'implantado' => true,
        ], $user);
    }

    public function test_checkout_status_inclui_superfrete(): void
    {
        $st = app(\App\Services\Checkout\CheckoutLinkService::class)->statusIntegracao();
        $this->assertArrayHasKey('superfrete', $st);
        $this->assertArrayHasKey('cobranca', $st);
        $this->assertArrayHasKey('implantado', $st);
        $this->assertSame('fake', $st['driver']);
    }
}
