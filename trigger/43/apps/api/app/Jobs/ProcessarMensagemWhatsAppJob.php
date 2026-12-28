<?php

namespace App\Jobs;

use App\Services\WhatsApp\WhatsAppAtendimentoService;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

/**
 * Atendimento WhatsApp fora do request, na fila própria "whatsapp".
 */
class ProcessarMensagemWhatsAppJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 80;

    public function __construct(public readonly int $mensagemId)
    {
        $this->onQueue('whatsapp');
    }

    public function handle(WhatsAppAtendimentoService $atendimento): void
    {
        $atendimento->processar($this->mensagemId);
    }
}
