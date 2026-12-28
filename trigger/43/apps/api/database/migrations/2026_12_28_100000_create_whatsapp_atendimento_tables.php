<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conversas e mensagens do atendimento WhatsApp.
 * ADR: docs/ADR_WHATSAPP_ATENDIMENTO.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('whatsapp_conversas', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('whatsapp', 20);
            $table->string('destino', 20);
            $table->string('nome_perfil', 180)->nullable();
            $table->foreignId('parceiro_id')->nullable()->constrained('parceiros')->nullOnDelete();
            $table->string('sessao', 40);
            $table->string('passo', 40)->default('inicio');
            $table->json('estado')->nullable();
            $table->timestamp('pausado_ate')->nullable();
            $table->string('pausa_motivo', 40)->nullable();
            $table->timestamp('ultima_mensagem_em')->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'whatsapp']);
            $table->index(['empresa_id', 'ultima_mensagem_em']);
        });

        Schema::create('whatsapp_mensagens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('conversa_id')->constrained('whatsapp_conversas')->cascadeOnDelete();
            $table->string('sessao', 40)->nullable();
            $table->string('message_id', 120);
            $table->string('autor', 16);
            $table->string('tipo', 16)->default('text');
            $table->text('texto')->nullable();
            $table->string('midia_ref', 80)->nullable();
            $table->string('midia_mime', 80)->nullable();
            $table->string('midia_nome', 180)->nullable();
            $table->string('status', 16)->default('PENDENTE');
            $table->string('erro', 255)->nullable();
            $table->timestamps();

            $table->unique(['empresa_id', 'message_id']);
            $table->index(['conversa_id', 'sessao']);
            $table->index(['autor', 'created_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('whatsapp_mensagens');
        Schema::dropIfExists('whatsapp_conversas');
    }
};
