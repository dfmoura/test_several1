<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Conteúdo físico de cada caixa de envio — a face CX: descreve o volume na mão.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedido_caixas_envio', function (Blueprint $table) {
            $table->decimal('qtde', 18, 4)->nullable()->after('origem');
            $table->string('unidade', 16)->nullable()->after('qtde');
            $table->json('conteudo')->nullable()->after('unidade');
        });
    }

    public function down(): void
    {
        Schema::table('pedido_caixas_envio', function (Blueprint $table) {
            $table->dropColumn(['qtde', 'unidade', 'conteudo']);
        });
    }
};
