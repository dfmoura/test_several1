<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Permite novo FAT após ESTORNO (1 FAT CONFIRMADO vigente por venda — regra no serviço).
 * Idempotente: a create original já usa índice composto; unique em venda_id pode não existir.
 */
return new class extends Migration
{
    public function up(): void
    {
        try {
            Schema::table('faturamentos', function (Blueprint $table) {
                $table->dropForeign(['venda_id']);
            });
            Schema::table('faturamentos', function (Blueprint $table) {
                $table->dropUnique(['venda_id']);
            });
            Schema::table('faturamentos', function (Blueprint $table) {
                $table->foreign('venda_id')->references('id')->on('vendas');
            });
        } catch (\Throwable) {
            // Unique legado ausente (caso canônico da create) — nada a relaxar.
        }

        try {
            Schema::table('faturamentos', function (Blueprint $table) {
                $table->index(['venda_id', 'status']);
            });
        } catch (\Throwable) {
            // Índice composto já existe.
        }
    }

    public function down(): void
    {
        // Não recria unique — create nunca teve unique em venda_id.
    }
};
