<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ciclo de amolação da faca no mapa. Sem estoque e sem SKU.
 * Norma: docs/ADR_FACA_AMOLACAO.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('orc_faca_amolacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('criado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('atualizado_por')->nullable()->constrained('users')->nullOnDelete();
            $table->string('codigo', 32);
            $table->string('prestador', 160);
            $table->string('os_prestador', 40)->nullable();
            $table->string('remessa_nf_numero', 40)->nullable();
            $table->date('enviado_em');
            $table->date('previsao_retorno')->nullable();
            $table->date('retornado_em')->nullable();
            $table->string('situacao', 20)->default('ENVIADA');
            $table->foreignId('nfse_tomada_id')->nullable()->constrained('nfse_tomadas')->nullOnDelete();
            $table->foreignId('dfe_documento_id')->nullable()->constrained('dfe_documentos')->nullOnDelete();
            $table->string('obs', 500)->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'codigo']);
            $table->unique(['empresa_id', 'nfse_tomada_id']);
            $table->unique(['empresa_id', 'dfe_documento_id']);
            $table->index(['empresa_id', 'situacao']);
        });

        Schema::create('orc_faca_amolacao_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->restrictOnDelete();
            $table->foreignId('amolacao_id')->constrained('orc_faca_amolacoes')->cascadeOnDelete();
            $table->foreignId('mapa_faca_id')->constrained('orc_mapa_facas')->restrictOnDelete();
            $table->timestamps();

            $table->unique(['amolacao_id', 'mapa_faca_id']);
            $table->index(['empresa_id', 'mapa_faca_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('orc_faca_amolacao_itens');
        Schema::dropIfExists('orc_faca_amolacoes');
    }
};
