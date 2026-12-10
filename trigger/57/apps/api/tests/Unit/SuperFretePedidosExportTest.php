<?php

namespace Tests\Unit;

use App\Services\Frete\FakeSuperFreteClient;
use App\Services\Frete\SuperFretePedidosExportService;
use Tests\TestCase;

class SuperFretePedidosExportTest extends TestCase
{
    public function test_export_txt_inclui_cliente_e_cabecalho(): void
    {
        $svc = new SuperFretePedidosExportService(new FakeSuperFreteClient);
        $out = $svc->exportarTxt();

        $this->assertSame(2, $out['total']);
        $this->assertStringEndsWith('.txt', $out['filename']);
        $this->assertStringContainsString("order_id\tstatus\tcarrier", $out['conteudo']);
        $this->assertStringContainsString('Cliente Fake', $out['conteudo']);
        $this->assertStringContainsString('52998224725', $out['conteudo']);
        $this->assertStringContainsString('Maria Destino', $out['conteudo']);
        $this->assertStringContainsString('fake-ord-001', $out['conteudo']);
    }

    public function test_filtro_status_reduz_lista(): void
    {
        $svc = new SuperFretePedidosExportService(new FakeSuperFreteClient);
        $out = $svc->exportarTxt(['status' => 'posted']);

        $this->assertSame(1, $out['total']);
        $this->assertStringContainsString('fake-ord-001', $out['conteudo']);
        $this->assertStringNotContainsString('fake-ord-002', $out['conteudo']);
    }
}
