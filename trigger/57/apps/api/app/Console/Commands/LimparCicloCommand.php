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
 * Limpa só o ciclo do dia: Receber NF → Estoque → Vendas → Emitir NF.
 * Preserva cadastros (empresa, A1, RBAC, parceiros, produtos, de-para, auditoria).
 * Opcional: --com-modelos (desliga produto.modelo_id e trunca modelos).
 */
class LimparCicloCommand extends Command
{
    protected $signature = 'literp:limpar-ciclo
                            {--force : Confirma a limpeza destrutiva do ciclo operacional}
                            {--com-modelos : Também limpa modelos (null em produtos.modelo_id)}';

    protected $description = 'Limpa Receber NF / Estoque / Vendas / Emitir NF — preserva cadastros e identidade fiscal';

    /**
     * Ordem segura com FK desligada (filhos → pais do ciclo).
     *
     * @var list<string>
     */
    private const TABELAS_CICLO = [
        // Emitir NF
        'documento_fiscal_saida_eventos',
        'documentos_fiscais_saida',
        'titulos',
        'faturamentos',
        // Vendas
        'venda_item_volumes',
        'venda_itens',
        'vendas',
        // Estoque
        'estoque_volumes',
        'estoque_movimentos',
        'estoque_saldos',
        // Receber NF
        'documentos_entrada',
        'dfe_sync_estados',
    ];

    /** @var list<string> */
    private const TABELAS_PRESERVAR_CHECK = [
        'empresas',
        'setups_fiscais',
        'certificados_a1',
        'users',
        'roles',
        'permissions',
        'parceiros',
        'produtos',
        'produto_fornecedor_codigos',
        'auditoria_eventos',
        'backlog_itens',
    ];

    public function handle(): int
    {
        if (! $this->option('force')) {
            $this->error('Abortado: use --force para confirmar a limpeza do ciclo.');

            return self::FAILURE;
        }

        $comModelos = (bool) $this->option('com-modelos');

        $empresa = Empresa::query()->first();
        if ($empresa === null) {
            $this->error('Nenhuma empresa cadastrada — recuse limpar sem âncora fiscal.');

            return self::FAILURE;
        }

        $a1 = CertificadoA1::query()->count();
        $users = User::query()->count();
        $this->info(sprintf(
            'Preservar: empresa=%s cnpj=%s · A1=%d · users=%d · parceiros/produtos intactos%s',
            $empresa->razao_social ?? '?',
            $empresa->cnpj ?? '?',
            $a1,
            $users,
            $comModelos ? ' · modelos=LIMPAR' : ' · modelos=preservar',
        ));

        $antesCiclo = [];
        foreach (self::TABELAS_CICLO as $t) {
            $antesCiclo[$t] = $this->safeCount($t);
        }
        $antesModelos = $this->safeCount('modelos');
        $antesProdutosComModelo = 0;
        if ($this->tableExists('produtos') && \Illuminate\Support\Facades\Schema::hasColumn('produtos', 'modelo_id')) {
            $antesProdutosComModelo = (int) DB::table('produtos')->whereNotNull('modelo_id')->count();
        }
        $antesPreservar = [];
        foreach (self::TABELAS_PRESERVAR_CHECK as $t) {
            $antesPreservar[$t] = $this->safeCount($t);
        }

        $serieDefault = (int) ($empresa->serie_nfe_default ?? 1) ?: 1;

        DB::statement('SET FOREIGN_KEY_CHECKS=0');
        try {
            foreach (self::TABELAS_CICLO as $tabela) {
                if (! $this->tableExists($tabela)) {
                    $this->warn("  skip (não existe): {$tabela}");

                    continue;
                }
                DB::table($tabela)->truncate();
                $this->line(sprintf('  truncate %s (%d)', $tabela, $antesCiclo[$tabela]));
            }

            if ($comModelos && $this->tableExists('modelos')) {
                // Produtos ficam; só solta o vínculo (nullOnDelete) antes do truncate.
                if (\Illuminate\Support\Facades\Schema::hasColumn('produtos', 'modelo_id')) {
                    $n = DB::table('produtos')->whereNotNull('modelo_id')->update(['modelo_id' => null]);
                    $this->line(sprintf('  produtos.modelo_id → null (%d)', $n));
                }
                DB::table('modelos')->truncate();
                $this->line(sprintf('  truncate modelos (%d)', $antesModelos));
            }
        } finally {
            DB::statement('SET FOREIGN_KEY_CHECKS=1');
        }

        // Série NF-e: próximo número = 1 (não apaga o controle; só zera contador)
        NfeSerieControle::query()->updateOrCreate(
            ['serie' => $serieDefault],
            ['ultimo_numero' => 0],
        );
        $this->line(sprintf('  nfe_series_controle serie=%d → ultimo_numero=0', $serieDefault));

        $removed = $this->limparXmlsCiclo();
        $this->info("XMLs operacionais removidos: {$removed}");

        // Guardrail: cadastros base não podem ter mudado
        $drift = [];
        foreach (self::TABELAS_PRESERVAR_CHECK as $t) {
            $depois = $this->safeCount($t);
            if ($depois !== $antesPreservar[$t]) {
                $drift[] = "{$t}: {$antesPreservar[$t]} → {$depois}";
            }
        }
        if ($drift !== []) {
            $this->error('ALERTA: contagem de cadastros mudou — '.$this->implodeSafe($drift));

            return self::FAILURE;
        }

        $rows = collect(self::TABELAS_CICLO)
            ->map(fn (string $t) => [$t, $antesCiclo[$t], $this->safeCount($t)]);
        if ($comModelos) {
            $rows = $rows->merge([
                ['modelos', $antesModelos, $this->safeCount('modelos')],
                ['produtos.c/modelo', $antesProdutosComModelo, (int) ((\Illuminate\Support\Facades\Schema::hasColumn('produtos', 'modelo_id'))
                    ? DB::table('produtos')->whereNotNull('modelo_id')->count()
                    : 0)],
            ]);
        }
        $rows = $rows->merge([
            ['nfe_series ultimo', '—', (string) (NfeSerieControle::query()->where('serie', $serieDefault)->value('ultimo_numero') ?? '?')],
            ['parceiros (preservado)', $antesPreservar['parceiros'], $this->safeCount('parceiros')],
            ['produtos (preservado)', $antesPreservar['produtos'], $this->safeCount('produtos')],
            ['empresas (preservado)', $antesPreservar['empresas'], $this->safeCount('empresas')],
            ['users (preservado)', $antesPreservar['users'], $this->safeCount('users')],
        ]);

        $this->table(['recurso', 'antes', 'depois'], $rows->all());

        $this->info($comModelos
            ? 'Ciclo + modelos limpos — produtos/parceiros/empresa/A1 intactos.'
            : 'Ciclo limpo — cadastros e identidade fiscal intactos.');

        return self::SUCCESS;
    }

    /** @param list<string> $parts */
    private function implodeSafe(array $parts): string
    {
        return implode('; ', $parts);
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

    private function limparXmlsCiclo(): int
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
