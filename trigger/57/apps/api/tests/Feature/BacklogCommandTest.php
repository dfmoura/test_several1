<?php

namespace Tests\Feature;

use App\Models\AuditoriaEvento;
use App\Models\BacklogItem;
use Database\Seeders\RbacSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/** Comandos Artisan do backlog — único caminho de escrita. */
class BacklogCommandTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->seed(RbacSeeder::class);
    }

    public function test_registrar_concluir_e_listar(): void
    {
        Carbon::setTestNow(Carbon::parse('2027-01-01 09:00:00', 'America/Sao_Paulo'));

        $this->artisan('backlog:registrar', ['demanda' => 'Ajustar etiqueta'])
            ->assertSuccessful()
            ->expectsOutputToContain('BLG-00001');

        $this->assertSame(1, BacklogItem::query()->count());
        $this->assertSame('ABERTO', BacklogItem::query()->first()?->concluido_em === null ? 'ABERTO' : 'CONCLUIDO');

        Carbon::setTestNow(Carbon::parse('2027-01-01 10:15:00', 'America/Sao_Paulo'));
        $this->artisan('backlog:concluir', [
            'codigo' => 'BLG-00001',
            'observacao' => 'Etiqueta ajustada e conferida na impressão.',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('1 h 15 min');

        $item = BacklogItem::query()->where('codigo', 'BLG-00001')->first();
        $this->assertNotNull($item?->concluido_em);

        $this->artisan('backlog:listar')
            ->assertSuccessful()
            ->expectsOutputToContain('BLG-00001');

        $this->assertTrue(AuditoriaEvento::query()->where('acao', 'backlog.registrar')->exists());
        $this->assertTrue(AuditoriaEvento::query()->where('acao', 'backlog.concluir')->exists());
    }

    public function test_registrar_vazio_e_concluir_duas_vezes_falham(): void
    {
        $this->artisan('backlog:registrar', ['demanda' => '   '])->assertFailed();

        $this->artisan('backlog:registrar', ['demanda' => 'Uma vez'])->assertSuccessful();
        $this->artisan('backlog:concluir', ['codigo' => 'BLG-00001'])->assertFailed();
        $this->artisan('backlog:concluir', [
            'codigo' => 'BLG-00001',
            'observacao' => 'Feito.',
        ])->assertSuccessful();
        $this->artisan('backlog:concluir', [
            'codigo' => 'BLG-00001',
            'observacao' => 'De novo.',
        ])->assertFailed();
        $this->artisan('backlog:concluir', [
            'codigo' => 'BLG-99999',
            'observacao' => 'Inexistente.',
        ])->assertFailed();
    }

    public function test_tempo_desconta_sono_e_historico_nao_duplica(): void
    {
        $svc = app(\App\Services\Backlog\BacklogService::class);
        $inicio = \Illuminate\Support\Carbon::parse('2026-12-07 22:50:00', 'America/Sao_Paulo');
        $fim = \Illuminate\Support\Carbon::parse('2026-12-08 06:00:00', 'America/Sao_Paulo');
        // 22:50–23:10 = 20 min; 05:30–06:00 = 30 min.
        $this->assertSame(50 * 60, \App\Services\Backlog\BacklogService::segundosUteis($inicio, $fim));

        $primeiro = $svc->lancarHistorico(
            'Publicar a instalação na nuvem',
            '2026-12-07 20:48:00',
            '2026-12-07 22:52:00',
            'Produção no ar, com DNS e a licença mensal conferidos.',
        );
        $this->assertTrue($primeiro['criado']);
        $this->assertSame('2 h 4 min', $primeiro['item']['tempo_rotulo']);

        $segundo = $svc->lancarHistorico(
            'Publicar a instalação na nuvem',
            '2026-12-07 20:48:00',
            '2026-12-07 22:52:00',
            'Produção no ar, com DNS e a licença mensal conferidos.',
        );
        $this->assertFalse($segundo['criado']);
        $this->assertSame(1, BacklogItem::query()->count());
    }

    public function test_corrigir_historico_atualiza_janela_e_observacao(): void
    {
        $svc = app(\App\Services\Backlog\BacklogService::class);
        $svc->lancarHistorico(
            'Texto antigo do setup fiscal',
            '2026-12-31 15:32:00',
            '2026-12-31 16:21:00',
            'Observação antiga.',
        );

        $this->artisan('backlog:corrigir-historico', [
            'codigo' => 'BLG-00001',
            'demanda' => 'Aumentar a área útil das telas e organizar a rolagem do menu e da tela.',
            'inicio' => '2026-12-31 15:54:00',
            'fim' => '2026-12-31 16:03:00',
            'observacao' => 'No desktop o menu e a área principal passaram a rolar cada um por dentro.',
        ])
            ->assertSuccessful()
            ->expectsOutputToContain('9 min');

        $item = BacklogItem::query()->where('codigo', 'BLG-00001')->first();
        $this->assertSame('Aumentar a área útil das telas e organizar a rolagem do menu e da tela.', $item?->demanda);
        $this->assertSame('No desktop o menu e a área principal passaram a rolar cada um por dentro.', $item?->observacao_conclusao);

        $this->artisan('backlog:corrigir-historico', [
            'codigo' => 'BLG-99999',
            'demanda' => 'Inexistente',
            'inicio' => '2026-12-31 15:54:00',
            'fim' => '2026-12-31 16:03:00',
            'observacao' => 'Não deve gravar.',
        ])->assertFailed();
    }
}
