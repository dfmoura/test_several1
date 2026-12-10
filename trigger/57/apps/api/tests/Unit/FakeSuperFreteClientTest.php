<?php

namespace Tests\Unit;

use App\Services\Frete\FakeSuperFreteClient;
use Tests\TestCase;

class FakeSuperFreteClientTest extends TestCase
{
    public function test_print_url_aponta_para_pdf_local_do_erp(): void
    {
        config(['app.url' => 'http://localhost:8057']);
        $client = new FakeSuperFreteClient;

        $pago = $client->pagarEtiquetas(['fake-abc123']);
        $this->assertSame(
            'http://localhost:8057/api/v1/public/frete/etiqueta-fake/fake-abc123.pdf',
            $pago['print_url'],
        );

        $print = $client->imprimirEtiquetas(['fake-abc123']);
        $this->assertSame($pago['print_url'], $print['url']);
        $this->assertStringNotContainsString('sandbox.superfrete.com', $print['url']);

        $conta = $client->consultarConta();
        $this->assertGreaterThan(0, (int) $conta['shipments_available']);

        $lista = $client->listarPedidos(['per_page' => 10]);
        $this->assertNotEmpty($lista['data']);
        $this->assertArrayHasKey('to', $lista['data'][0]);
        $this->assertSame(1, $lista['meta']['page']);
    }
}
