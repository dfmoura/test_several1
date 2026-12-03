<?php

namespace Tests\Unit;

use App\Services\Dfe\DfeCaixaService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/**
 * Gate de sync DF-e (padrão 43) — sem falar com SEFAZ.
 */
class DfeCaixaBloqueioTest extends TestCase
{
    use RefreshDatabase;

    public function test_sem_empresa_bloqueia_com_mensagem_acionavel(): void
    {
        $svc = $this->app->make(DfeCaixaService::class);
        $motivo = $svc->motivoBloqueio(null);

        $this->assertNotNull($motivo);
        $this->assertStringContainsString('Empresa não cadastrada', (string) $motivo);
    }

    public function test_status_expoe_pode_sincronizar_e_proximo_passo(): void
    {
        $svc = $this->app->make(DfeCaixaService::class);
        $st = $svc->status();

        $this->assertArrayHasKey('pode_sincronizar', $st);
        $this->assertArrayHasKey('proximo_passo', $st);
        $this->assertArrayHasKey('sync_bloqueio', $st);
        $this->assertSame('cadastrar_empresa', $st['proximo_passo']);
        $this->assertFalse($st['pode_sincronizar']);
        $this->assertFalse($st['empresa_ok']);
    }

    public function test_enfileirar_sem_empresa_falha_antes_do_job(): void
    {
        $this->expectException(\Illuminate\Validation\ValidationException::class);

        $this->app->make(DfeCaixaService::class)->enfileirarSync('delta');
    }
}
