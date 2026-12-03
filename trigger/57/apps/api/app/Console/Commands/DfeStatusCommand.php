<?php

namespace App\Console\Commands;

use App\Services\Dfe\DfeCaixaService;
use Illuminate\Console\Command;

/**
 * Prontidão DF-e (entrada) — espelho de nfe:serie status, padrão 43.
 */
class DfeStatusCommand extends Command
{
    protected $signature = 'dfe:status';

    protected $description = 'Status da caixa DF-e: empresa, A1, stage, NSU, bloqueios';

    public function handle(DfeCaixaService $caixa): int
    {
        $st = $caixa->status();

        $this->info('Stage: '.$st['stage']);
        $this->info('Driver: '.$st['driver']);
        $this->info('Empresa: '.($st['empresa_ok'] ? 'SIM · CNPJ '.$st['empresa_cnpj'] : 'NÃO'));
        $this->info('A1 apto: '.($st['a1_apto'] ? 'SIM' : 'NÃO'));
        $this->info('Pode sincronizar: '.($st['pode_sincronizar'] ? 'SIM' : 'NÃO'));
        $this->info(
            'Estado '.$st['estado']['sync_status']
            .' · NSU '.$st['estado']['ult_nsu']
            .' · na caixa '.$st['caixa']['na_caixa']
        );
        $this->info('Próximo passo: '.$st['proximo_passo']);

        if ($st['sync_bloqueio']) {
            $this->warn('Bloqueio: '.$st['sync_bloqueio']);
        }
        if ($st['estado']['last_error']) {
            $this->warn('Último erro: '.$st['estado']['last_error']);
        }
        foreach ($st['avisos'] as $aviso) {
            $this->line('· '.$aviso);
        }

        $pronto = $st['empresa_ok'] && ($st['stage'] === 'local' || $st['a1_apto'] || $st['driver'] === 'fake');
        $this->info('Pronto para sync DF-e = '.($pronto && $st['pode_sincronizar'] ? 'SIM' : ($pronto ? 'QUASE (aguardando idle/cooldown)' : 'NÃO')));

        return self::SUCCESS;
    }
}
