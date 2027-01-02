<?php

namespace App\Console\Commands;

use App\Services\Backlog\BacklogService;
use Illuminate\Console\Command;
use Illuminate\Validation\ValidationException;

class BacklogCorrigirHistoricoCommand extends Command
{
    protected $signature = 'backlog:corrigir-historico
                            {codigo : Código BLG- da demanda}
                            {demanda : Texto da demanda}
                            {inicio : Início em America/Sao_Paulo}
                            {fim : Fim em America/Sao_Paulo}
                            {observacao : Observação da conclusão}';

    protected $description = 'Corrige demanda, início, fim e observação de um lançamento histórico já concluído';

    public function handle(BacklogService $backlog): int
    {
        try {
            $item = $backlog->corrigirHistorico(
                (string) $this->argument('codigo'),
                (string) $this->argument('demanda'),
                (string) $this->argument('inicio'),
                (string) $this->argument('fim'),
                (string) $this->argument('observacao'),
            );
        } catch (ValidationException $e) {
            foreach ($e->errors() as $mensagens) {
                foreach ($mensagens as $mensagem) {
                    $this->error($mensagem);
                }
            }

            return self::FAILURE;
        }

        $this->info('Lançamento histórico corrigido.');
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
