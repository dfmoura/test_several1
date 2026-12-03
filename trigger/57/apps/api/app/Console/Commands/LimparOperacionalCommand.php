<?php

namespace App\Console\Commands;

use App\Models\CertificadoA1;
use App\Models\Empresa;
use App\Models\NfeSerieControle;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Zera dados operacionais/lab e preserva identidade fiscal mínima:
 * empresa + A1 + usuários/RBAC (necessário para login).
 */
class LimparOperacionalCommand extends Command
{
    protected $signature = 'literp:limpar-operacional
                            {--force : Confirma a limpeza destrutiva}';

    protected $description = 'Limpa operações (vendas/NF/estoque/parceiros/…) preservando empresa + certificado A1 + RBAC';

    /** @var list<string> */
    private const TABELAS_OPERACIONAIS = [
        'documento_fiscal_saida_eventos',
        'documentos_fiscais_saida',
        'titulos',
        'faturamentos',
        'venda_item_volumes',
        'venda_itens',
        'vendas',
        'estoque_volumes',
        'estoque_movimentos',
        'estoque_saldos',
        'produto_fornecedor_codigos',
        'produtos',
        'documentos_entrada',
        'parceiros',
        'auditoria_eventos',
        'dfe_sync_estados',
        'nfe_series_controle',
        'personal_access_tokens',
        'sessions',
        'jobs',
        'job_batches',
        'failed_jobs',
        'cache',
        'cache_locks',
    ];

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('Abortado: use --force para confirmar a limpeza operacional.');

            return self::FAILURE;
        }

        $empresa = Empresa::query()->first();
        $a1Count = CertificadoA1::query()->count();
        $users = User::query()->count();

        if ($empresa === null) {
            $this->error('Nenhuma empresa cadastrada — recuse limpar sem âncora fiscal.');

            return self::FAILURE;
        }
        if ($a1Count < 1) {
            $this->warn('Atenção: nenhum certificado A1 no banco (seguindo mesmo assim).');
        }

        $this->info(sprintf(
            'Preservar: empresa=%s cnpj=%s crt=%s · A1=%d · users=%d',
            $empresa->razao_social ?? '?',
            $empresa->cnpj ?? '?',
            (string) ($empresa->crt ?? '?'),
            $a1Count,
            $users,
        ));

        $serieDefault = (int) ($empresa->serie_nfe_default ?? 1) ?: 1;

        // TRUNCATE no MySQL faz commit implícito — sem wrapper de transaction.
        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (self::TABELAS_OPERACIONAIS as $tabela) {
                if (! $this->tableExists($tabela)) {
                    continue;
                }
                $antes = (int) DB::table($tabela)->count();
                DB::table($tabela)->truncate();
                $this->line("  truncate {$tabela} ({$antes})");
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // Série NF-e limpa: próximo emit = 1
        NfeSerieControle::query()->updateOrCreate(
            ['serie' => $serieDefault],
            ['ultimo_numero' => 0],
        );

        $removed = $this->limparArquivosOperacionais();
        $this->info("Arquivos operacionais removidos: {$removed}");

        $this->table(
            ['recurso', 'qtd'],
            [
                ['empresas', Empresa::query()->count()],
                ['certificados_a1', CertificadoA1::query()->count()],
                ['users', User::query()->count()],
                ['parceiros', $this->safeCount('parceiros')],
                ['produtos', $this->safeCount('produtos')],
                ['vendas', $this->safeCount('vendas')],
                ['faturamentos', $this->safeCount('faturamentos')],
                ['documentos_fiscais_saida', $this->safeCount('documentos_fiscais_saida')],
                ['documentos_entrada', $this->safeCount('documentos_entrada')],
                ['estoque_saldos', $this->safeCount('estoque_saldos')],
                ['auditoria_eventos', $this->safeCount('auditoria_eventos')],
                ['nfe_series_controle', $this->safeCount('nfe_series_controle')],
            ],
        );

        $this->info('Limpeza operacional concluída — empresa + A1 intactos.');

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

    private function limparArquivosOperacionais(): int
    {
        $disk = Storage::disk('local');
        $removed = 0;

        foreach (['private/saidas', 'private/entradas', 'saidas', 'entradas', 'dfe-inbox'] as $dir) {
            if (! $disk->exists($dir)) {
                continue;
            }
            foreach ($disk->files($dir) as $file) {
                if (! str_ends_with(strtolower($file), '.xml')) {
                    continue;
                }
                $disk->delete($file);
                $removed++;
            }
        }

        return $removed;
    }
}
