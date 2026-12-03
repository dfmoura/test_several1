<?php

namespace App\Console\Commands;

use App\Services\Dfe\DfeCaixaService;
use Illuminate\Console\Command;

class DfeSyncCommand extends Command
{
    protected $signature = 'dfe:sync {--modo=delta : delta|hidratar} {--queue : Enfileira em vez de executar agora}';

    protected $description = 'Sync DF-e (local = no-op SEFAZ; homolog/prod = AN na próxima fatia)';

    public function handle(DfeCaixaService $caixa): int
    {
        $modo = (string) $this->option('modo');
        if ($this->option('queue')) {
            $out = $caixa->enfileirarSync($modo);
            $this->info($out['mensagem']);

            return self::SUCCESS;
        }

        $out = $caixa->executarSync($modo);
        $this->info($out['mensagem'] ?? 'ok');
        $this->line('importados='.($out['importados'] ?? 0).' chamado='.json_encode($out['chamado'] ?? false));

        return self::SUCCESS;
    }
}
