<?php

namespace App\Console\Commands;

use App\Models\WhatsAppConversa;
use App\Models\WhatsAppMensagem;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Storage;

class LimparWhatsAppAtendimento extends Command
{
    protected $signature = 'whatsapp:limpar';

    protected $description = 'Remove mensagens antigas e artes temporárias do atendimento WhatsApp';

    public function handle(): int
    {
        $dias = max(7, (int) config('erp.whatsapp_atendimento.retencao_dias', 90));
        $corte = now()->subDays($dias);

        $mensagens = WhatsAppMensagem::query()->where('created_at', '<', $corte)->delete();
        $conversas = WhatsAppConversa::query()->where('updated_at', '<', $corte)->delete();

        $disco = Storage::disk('local');
        $limite = now()->subDays(2)->getTimestamp();
        foreach ($disco->allFiles('whatsapp-artes') as $arquivo) {
            if ($disco->lastModified($arquivo) < $limite) {
                $disco->delete($arquivo);
            }
        }

        $this->info("Mensagens removidas: {$mensagens}. Conversas removidas: {$conversas}.");

        return self::SUCCESS;
    }
}
