<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Identidade CX: das caixas de envio do PED (revenda e misto).
 * Só-etiqueta continua em pa_embalagem_caixas. Sem saldo / sem MOV.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('pedido_caixas_envio', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('pedido_id')->constrained('pedidos')->cascadeOnDelete();
            $table->foreignId('pedido_item_id')->nullable()->constrained('pedido_itens')->nullOnDelete();
            $table->foreignId('caixa_produto_id')->nullable()->constrained('produtos')->nullOnDelete();
            $table->unsignedInteger('sequencia');
            $table->string('codigo', 48);
            $table->string('origem', 16); // REVENDA | MISTO
            $table->string('qr_token', 64)->nullable();
            $table->timestamps();

            $table->unique(['pedido_id', 'sequencia']);
            $table->unique(['empresa_id', 'codigo']);
            $table->index(['empresa_id', 'pedido_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('pedido_caixas_envio');
    }
};
