<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estoque_movimentos', function (Blueprint $table) {
            $table->foreignId('documento_fiscal_saida_id')
                ->nullable()
                ->after('documento_entrada_id')
                ->constrained('documentos_fiscais_saida')
                ->nullOnDelete();
            $table->unique(['documento_fiscal_saida_id', 'n_item'], 'estoque_mov_dfs_item_unique');
        });
    }

    public function down(): void
    {
        Schema::table('estoque_movimentos', function (Blueprint $table) {
            $table->dropUnique('estoque_mov_dfs_item_unique');
            $table->dropConstrainedForeignId('documento_fiscal_saida_id');
        });
    }
};
