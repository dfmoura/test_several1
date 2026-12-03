<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

/**
 * Zera só o estoque (saldos, volumes, movimentos e vínculos de picking).
 * Preserva produtos, parceiros, vendas, empresa e RBAC.
 */
class LimparEstoqueCommand extends Command
{
    protected $signature = 'literp:limpar-estoque
                            {--force : Confirma a limpeza destrutiva do estoque}';

    protected $description = 'Limpa estoque (saldos/volumes/MOV/picking) preservando cadastros e vendas';

    /** @var list<string> */
    private const TABELAS = [
        'venda_item_volumes',
        'estoque_volumes',
        'estoque_movimentos',
        'estoque_saldos',
    ];

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('Abortado: use --force para confirmar a limpeza do estoque.');

            return self::FAILURE;
        }

        $antes = [];
        foreach (self::TABELAS as $tabela) {
            $antes[$tabela] = $this->safeCount($tabela);
        }

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (self::TABELAS as $tabela) {
                if (! $this->tableExists($tabela)) {
                    continue;
                }
                DB::table($tabela)->truncate();
                $this->line(sprintf('  truncate %s (%d)', $tabela, $antes[$tabela]));
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        $this->table(
            ['tabela', 'antes', 'depois'],
            collect(self::TABELAS)->map(fn (string $t) => [$t, $antes[$t], $this->safeCount($t)])->all(),
        );

        $this->info('Estoque limpo.');

        return self::SUCCESS;
    }

    private function tableExists(string $table): bool
    {
        return DB::getSchemaBuilder()->hasTable($table);
    }

    private function safeCount(string $table): int
    {
        if (! $this->tableExists($table)) {
            return 0;
        }

        return (int) DB::table($table)->count();
    }
}
