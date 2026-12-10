<?php

namespace Tests\Unit;

use App\Support\OutboundTlsCa;
use Tests\TestCase;

class OutboundTlsCaTest extends TestCase
{
    public function test_opcoes_incluem_cainfo_quando_bundle_existe(): void
    {
        $bundle = OutboundTlsCa::resolverBundle();
        if ($bundle === null) {
            $this->markTestSkipped('Sem ca-certificates.crt neste ambiente.');
        }

        $opcoes = OutboundTlsCa::opcoesCurl();

        $this->assertSame($bundle, $opcoes[CURLOPT_CAINFO]);
        $this->assertTrue($opcoes[CURLOPT_SSL_VERIFYPEER]);
        $this->assertSame(2, $opcoes[CURLOPT_SSL_VERIFYHOST]);
    }

    public function test_config_erp_tls_ca_bundle_tem_prioridade(): void
    {
        $tmp = sys_get_temp_dir().'/erp_ca_'.bin2hex(random_bytes(4)).'.crt';
        file_put_contents($tmp, "-----BEGIN CERTIFICATE-----\nMIIB\n-----END CERTIFICATE-----\n");

        config(['erp.tls.ca_bundle' => $tmp]);

        $this->assertSame($tmp, OutboundTlsCa::resolverBundle());
        $this->assertSame($tmp, OutboundTlsCa::opcoesCurl()[CURLOPT_CAINFO]);

        @unlink($tmp);
    }
}
