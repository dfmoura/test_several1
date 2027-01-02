<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Pedido do WhatsApp na mesma estrutura do orçamento:
 * cada etiqueta é um item; cada arte do item é um modelo com a sua quantidade.
 * ADR: docs/ADR_WHATSAPP_ATENDIMENTO.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pre_orcamentos', function (Blueprint $table) {
            $table->json('itens')->nullable()->after('acabamento_texto');
        });
    }

    public function down(): void
    {
        Schema::table('pre_orcamentos', function (Blueprint $table) {
            $table->dropColumn('itens');
        });
    }
};
