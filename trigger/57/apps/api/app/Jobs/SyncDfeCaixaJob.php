<?php

namespace App\Jobs;

use App\Services\Dfe\DfeCaixaService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;

class SyncDfeCaixaJob implements ShouldQueue
{
    use Queueable;

    public function __construct(public readonly string $modo = 'delta') {}

    public function handle(DfeCaixaService $caixa): void
    {
        $result = $caixa->executarSync($this->modo);
        Log::info('dfe.sync.job', [
            'modo' => $this->modo,
            'chamado' => $result['chamado'] ?? false,
            'importados' => $result['importados'] ?? 0,
            'mensagem' => $result['mensagem'] ?? null,
        ]);
    }
}
