<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Índices para webhook Inter e checkout público (P1-09) — sem alterar dados.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table): void {
            $table->index('cobranca_codigo_solicitacao', 'vendas_cobranca_codigo_idx');
            $table->index('checkout_frete_token', 'vendas_checkout_frete_token_idx');
            $table->index('checkout_cobranca_token', 'vendas_checkout_cobranca_token_idx');
        });
    }

    public function down(): void
    {
        Schema::table('vendas', function (Blueprint $table): void {
            $table->dropIndex('vendas_cobranca_codigo_idx');
            $table->dropIndex('vendas_checkout_frete_token_idx');
            $table->dropIndex('vendas_checkout_cobranca_token_idx');
        });
    }
};
