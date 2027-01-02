<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Observação da conclusão do backlog (ADR-031).
 * Preenchida só no comando de concluir; a tela continua só leitura.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('backlog_itens')) {
            return;
        }

        if (! Schema::hasColumn('backlog_itens', 'observacao_conclusao')) {
            Schema::table('backlog_itens', function (Blueprint $table) {
                $table->string('observacao_conclusao', 500)->nullable()->after('concluido_em');
            });
        }
    }

    public function down(): void
    {
        if (Schema::hasTable('backlog_itens') && Schema::hasColumn('backlog_itens', 'observacao_conclusao')) {
            Schema::table('backlog_itens', function (Blueprint $table) {
                $table->dropColumn('observacao_conclusao');
            });
        }
    }
};
