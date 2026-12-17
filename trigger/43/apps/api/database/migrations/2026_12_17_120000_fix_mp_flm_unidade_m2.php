<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Filmes BOPP (MP-FLM) com M=M fora do padrão do grupo M2=M2 (ADR_CADASTRO_INSUMO_VOLUME).
 * Só corrige SKU sem saldo, lote ou movimento — não reescreve histórico operacional.
 */
return new class extends Migration
{
    /** @var list<string> */
    private const GRUPOS_M2 = ['MP-PAP', 'MP-FLM', 'MP-LAM', 'MP-RET'];

    public function up(): void
    {
        if (! Schema::hasTable('produtos')) {
            return;
        }

        $candidatos = DB::table('produtos')
            ->whereNull('deleted_at')
            ->whereIn('grupo', self::GRUPOS_M2)
            ->whereRaw("UPPER(REPLACE(TRIM(unidade_interna), '²', '2')) = 'M'")
            ->whereRaw("UPPER(REPLACE(TRIM(unidade_comercial), '²', '2')) = 'M'")
            ->get(['id', 'codigo', 'empresa_id']);

        foreach ($candidatos as $produto) {
            if (! $this->semHistoricoOperacional((int) $produto->id)) {
                continue;
            }

            DB::table('produtos')->where('id', $produto->id)->update([
                'unidade_comercial' => 'M2',
                'unidade_interna' => 'M2',
                'fator_conversao' => '1',
                'updated_at' => now(),
            ]);
        }
    }

    public function down(): void
    {
        // Irreversível: M em filme/papel era cadastro fora da norma do grupo.
    }

    private function semHistoricoOperacional(int $produtoId): bool
    {
        if (Schema::hasTable('estoque_saldos')) {
            $temSaldo = DB::table('estoque_saldos')
                ->where('produto_id', $produtoId)
                ->whereRaw('qtde <> 0')
                ->exists();
            if ($temSaldo) {
                return false;
            }
        }

        if (Schema::hasTable('estoque_lotes')) {
            $temLote = DB::table('estoque_lotes')
                ->where('produto_id', $produtoId)
                ->when(
                    Schema::hasColumn('estoque_lotes', 'deleted_at'),
                    fn ($q) => $q->whereNull('deleted_at'),
                )
                ->exists();
            if ($temLote) {
                return false;
            }
        }

        if (Schema::hasTable('estoque_movimento_itens')) {
            $temMov = DB::table('estoque_movimento_itens')
                ->where('produto_id', $produtoId)
                ->exists();
            if ($temMov) {
                return false;
            }
        }

        if (Schema::hasTable('estoque_ajustes')) {
            $temAjuste = DB::table('estoque_ajustes')
                ->where('produto_id', $produtoId)
                ->when(
                    Schema::hasColumn('estoque_ajustes', 'deleted_at'),
                    fn ($q) => $q->whereNull('deleted_at'),
                )
                ->exists();
            if ($temAjuste) {
                return false;
            }
        }

        return true;
    }
};
