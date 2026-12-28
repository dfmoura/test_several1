<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pré-orçamento coletado no WhatsApp. Sem preço: o ORC nasce depois, no motor.
 * ADR: docs/ADR_WHATSAPP_ATENDIMENTO.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pre_orcamentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('codigo', 32);
            $table->foreignId('parceiro_id')->nullable()->constrained('parceiros')->nullOnDelete();
            $table->foreignId('orcamento_id')->nullable()->constrained('orcamentos')->nullOnDelete();
            $table->string('status', 24)->default('ABERTO');
            $table->string('origem', 24)->default('WHATSAPP');
            $table->string('conversa_ref', 80)->nullable();
            $table->string('whatsapp', 20);
            $table->string('contato_nome', 180)->nullable();
            $table->string('uso_etiqueta', 500)->nullable();
            $table->string('tamanho_texto', 80)->nullable();
            $table->decimal('largura_mm', 10, 2)->nullable();
            $table->decimal('altura_mm', 10, 2)->nullable();
            $table->unsignedInteger('quantidade_rolos')->nullable();
            $table->unsignedInteger('etiq_por_rolo')->default(1000);
            $table->string('arte_path', 255)->nullable();
            $table->string('arte_mime', 80)->nullable();
            $table->string('arte_nome', 180)->nullable();
            $table->string('arte_link', 500)->nullable();
            $table->text('texto_original')->nullable();
            $table->json('pendencias')->nullable();
            $table->json('cadastro_snapshot')->nullable();
            $table->json('conversa_snapshot')->nullable();
            $table->timestamp('assumido_em')->nullable();
            $table->foreignId('assumido_por')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['empresa_id', 'codigo']);
            $table->index(['empresa_id', 'status']);
            $table->index(['empresa_id', 'whatsapp']);
            $table->unique(['empresa_id', 'conversa_ref']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pre_orcamentos');
    }
};
