<?php

namespace App\Console\Commands;

use App\Services\Backlog\BacklogService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class BacklogRegistrarCommand extends Command
{
    protected $signature = 'backlog:registrar {demanda : Texto da demanda}';

    protected $description = 'Registra uma demanda no backlog com data/hora de início agora';

    public function handle(BacklogService $backlog): int
    {
        try {
            $item = $backlog->registrar((string) $this->argument('demanda'));
        } catch (ValidationException $e) {
            foreach ($e->errors() as $mensagens) {
                foreach ($mensagens as $mensagem) {
                    $this->error($mensagem);
                }
            }

            return self::FAILURE;
        }

        $this->info('Demanda registrada.');
        $this->line('Código: '.$item['codigo']);
        $this->line('Demanda: '.$item['demanda']);
        $this->line('Início: '.$this->quando($item['iniciado_em'] ?? null));
        $this->line('Situação: ABERTO');

        return self::SUCCESS;
    }

    private function quando(?string $iso): string
    {
        if ($iso === null || $iso === '') {
            return '—';
        }

        return \Carbon\Carbon::parse($iso)->timezone(BacklogService::FUSO)->format('d/m/Y H:i:s');
    }
}
