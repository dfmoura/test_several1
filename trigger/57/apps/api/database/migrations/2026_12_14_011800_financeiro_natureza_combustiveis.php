<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Acrescenta natureza "Combustíveis e Lubrificantes" no Financeiro (Tipo).
 * Aditivo: não altera naturezas existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (DB::table('financeiro_naturezas')->where('codigo', 'DESP-COMB')->exists()) {
            return;
        }

        $now = now();
        DB::table('financeiro_naturezas')->insert([
            'codigo' => 'DESP-COMB',
            'nome' => 'Combustíveis e Lubrificantes',
            'grupo' => 'DESPESA',
            'ativo' => true,
            'sistema' => true,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    public function down(): void
    {
        DB::table('financeiro_naturezas')->where('codigo', 'DESP-COMB')->delete();
    }
};
