<?php

namespace Tests\Unit;

use App\Services\Auth\TotpService;
use Tests\TestCase;

class TotpServiceTest extends TestCase
{
    public function test_gera_e_valida_codigo_na_janela(): void
    {
        $totp = new TotpService;
        $secret = $totp->generateSecret();
        $code = $totp->code($secret);

        $this->assertMatchesRegularExpression('/^\d{6}$/', $code);
        $this->assertTrue($totp->verify($secret, $code));
        $this->assertFalse($totp->verify($secret, '000000'));
    }

    public function test_otpauth_uri_contem_issuer_e_secret(): void
    {
        $totp = new TotpService;
        $secret = 'JBSWY3DPEHPK3PXP';
        $uri = $totp->otpauthUri($secret, 'admin@literp.local');

        $this->assertStringStartsWith('otpauth://totp/', $uri);
        $this->assertStringContainsString('secret=JBSWY3DPEHPK3PXP', $uri);
        $this->assertStringContainsString('issuer=LITERP', $uri);
        // Google Authenticator exige ':' literal no label (não %3A)
        $this->assertStringContainsString('otpauth://totp/LITERP:admin%40literp.local?', $uri);
        $this->assertStringNotContainsString('%3A', $uri);
    }

    public function test_vetor_rfc_conhecido(): void
    {
        // Secret "12345678901234567890" em Base32 = GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ
        $totp = new TotpService;
        $secret = 'GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ';
        // TOTP @ 1111111109 → 081804 (RFC 6238 SHA1, 6 dígitos)
        $this->assertSame('081804', $totp->code($secret, 1111111109));
        $nowCode = $totp->code($secret);
        $this->assertTrue($totp->verify($secret, $nowCode, window: 0));
    }
}
