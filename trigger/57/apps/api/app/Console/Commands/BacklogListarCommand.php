<?php

namespace App\Console\Commands;

use App\Services\Backlog\BacklogService;
use Illuminate\Console\Command;

class BacklogListarCommand extends Command
{
    protected $signature = 'backlog:listar
                            {--situacao=todos : abertos|concluidos|todos}
                            {--q= : Busca por código ou demanda}';

    protected $description = 'Lista as demandas do backlog (consulta)';

    public function handle(BacklogService $backlog): int
    {
        $situacao = strtolower(trim((string) $this->option('situacao')));
        if (! in_array($situacao, ['abertos', 'concluidos', 'todos'], true)) {
            $this->error('Situação inválida. Use abertos, concluidos ou todos.');

            return self::FAILURE;
        }

        $itens = $backlog->listar(
            $this->option('q') !== null ? (string) $this->option('q') : null,
            $situacao === 'todos' ? null : $situacao,
        );

        if ($itens === []) {
            $this->info('Nenhuma demanda neste filtro.');

            return self::SUCCESS;
        }

        $this->table(
            ['Código', 'Demanda', 'Início', 'Fim', 'Tempo', 'Observação', 'Situação'],
            array_map(fn (array $item) => [
                $item['codigo'],
                $item['demanda'],
                $this->quando($item['iniciado_em'] ?? null),
                $this->quando($item['concluido_em'] ?? null),
                $item['tempo_rotulo'] ?? 'em andamento',
                $item['observacao_conclusao'] ?? '—',
                $item['situacao'],
            ], $itens),
        );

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
