<?php

namespace App\Console\Commands;

use App\Services\Backlog\BacklogService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class BacklogConcluirCommand extends Command
{
    protected $signature = 'backlog:concluir
                            {codigo : Código BLG- da demanda}
                            {observacao? : Observação da conclusão}';

    protected $description = 'Conclui uma demanda do backlog com data/hora de fim agora e a observação do que foi feito';

    public function handle(BacklogService $backlog): int
    {
        try {
            $item = $backlog->concluir(
                (string) $this->argument('codigo'),
                (string) ($this->argument('observacao') ?? ''),
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $mensagens) {
                foreach ($mensagens as $mensagem) {
                    $this->error($mensagem);
                }
            }

            return self::FAILURE;
        }

        $this->info('Demanda concluída.');
        $this->line('Código: '.$item['codigo']);
        $this->line('Demanda: '.$item['demanda']);
        $this->line('Início: '.$this->quando($item['iniciado_em'] ?? null));
        $this->line('Fim: '.$this->quando($item['concluido_em'] ?? null));
        $this->line('Tempo: '.($item['tempo_rotulo'] ?? '—'));
        $this->line('Observação: '.($item['observacao_conclusao'] ?? '—'));
        $this->line('Situação: CONCLUIDO');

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
