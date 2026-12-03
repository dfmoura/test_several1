<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BL-019 — eventos cancel/CC-e + permite SAIDA_VENDA e ESTORNO no mesmo DFS/item.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('documento_fiscal_saida_eventos')) {
            Schema::create('documento_fiscal_saida_eventos', function (Blueprint $table) {
                $table->id();
                $table->foreignId('documento_fiscal_saida_id')->constrained('documentos_fiscais_saida')->cascadeOnDelete();
                $table->string('tipo', 20); // CANCELAMENTO|CCE
                $table->string('tp_evento', 6); // 110111|110110
                $table->unsignedTinyInteger('n_seq_evento')->default(1);
                $table->string('status', 20)->default('PROCESSANDO'); // PROCESSANDO|AUTORIZADO|REJEITADO|ERRO
                $table->string('protocolo', 44)->nullable();
                $table->string('mensagem', 500)->nullable();
                $table->string('justificativa', 255)->nullable();
                $table->longText('xml_envio')->nullable();
                $table->longText('xml_retorno')->nullable();
                $table->json('response_json')->nullable();
                $table->timestamp('autorizado_em')->nullable();
                $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
                $table->timestamps();

                $table->index(['documento_fiscal_saida_id', 'tipo', 'n_seq_evento'], 'dfs_evt_doc_tipo_seq');
            });
        }

        Schema::table('estoque_movimentos', function (Blueprint $table) {
            // MySQL: o unique antigo indexa a FK — dropar FK antes do índice.
            $table->dropForeign(['documento_fiscal_saida_id']);
        });

        Schema::table('estoque_movimentos', function (Blueprint $table) {
            // Preferível: dropUnique pelo nome conhecido da migration anterior.
            try {
                $table->dropUnique('estoque_mov_dfs_item_unique');
            } catch (\Throwable) {
                // já removido em tentativa parcial
            }
        });

        Schema::table('estoque_movimentos', function (Blueprint $table) {
            $table->unique(
                ['documento_fiscal_saida_id', 'n_item', 'tipo'],
                'estoque_mov_dfs_item_tipo_unique'
            );
            $table->foreign('documento_fiscal_saida_id')
                ->references('id')
                ->on('documentos_fiscais_saida')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('estoque_movimentos', function (Blueprint $table) {
            $table->dropForeign(['documento_fiscal_saida_id']);
        });

        Schema::table('estoque_movimentos', function (Blueprint $table) {
            try {
                $table->dropUnique('estoque_mov_dfs_item_tipo_unique');
            } catch (\Throwable) {
            }
            $table->unique(['documento_fiscal_saida_id', 'n_item'], 'estoque_mov_dfs_item_unique');
            $table->foreign('documento_fiscal_saida_id')
                ->references('id')
                ->on('documentos_fiscais_saida')
                ->nullOnDelete();
        });

        Schema::dropIfExists('documento_fiscal_saida_eventos');
    }
};
