<?php

namespace App\Jobs;

use App\Services\Frete\FreteEtiquetaService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * BL-041 — gera/paga etiqueta SuperFrete fora do request HTTP (ADR-017).
 * Timeout alinhado ao worker (240s) e REDIS_QUEUE_RETRY_AFTER (>=300).
 */
class EmitirEtiquetaFreteJob implements ShouldQueue
{
    use Queueable;

    /** Uma tentativa: cobrança SuperFrete não deve repetir automaticamente. */
    public int $tries = 1;

    /** cart/checkout + espera PDF (~2 min) — alinhado ao worker --timeout=240. */
    public int $timeout = 230;

    public function __construct(
        public readonly int $faturamentoId,
        public readonly ?int $userId = null,
    ) {}

    public function handle(FreteEtiquetaService $etiquetas): void
    {
        $out = $etiquetas->executarJob($this->faturamentoId);
        Log::info('frete.etiqueta.job', [
            'faturamento_id' => $this->faturamentoId,
            'user_id' => $this->userId,
            'etiqueta_id' => $out['etiqueta_id'] ?? null,
            'status' => $out['status'] ?? null,
            'tem_print' => ! empty($out['print_url']),
        ]);
    }

    public function failed(?\Throwable $e): void
    {
        $msg = 'Falha no job de etiqueta.';
        if ($e instanceof ValidationException) {
            foreach ($e->errors() as $msgs) {
                foreach ((array) $msgs as $m) {
                    if (is_string($m) && $m !== '') {
                        $msg = $m;
                        break 2;
                    }
                }
            }
        } elseif ($e) {
            $msg = $e->getMessage() !== '' ? $e->getMessage() : $msg;
        }

        try {
            app(FreteEtiquetaService::class)->marcarJobFalhou($this->faturamentoId, $msg);
        } catch (\Throwable) {
            // best-effort
        }

        Log::warning('frete.etiqueta.job.failed', [
            'faturamento_id' => $this->faturamentoId,
            'user_id' => $this->userId,
            'erro' => $msg,
        ]);
    }
}
