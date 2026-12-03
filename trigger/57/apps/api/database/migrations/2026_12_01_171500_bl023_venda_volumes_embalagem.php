<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BL-023/024 — picking de rolos na venda + embalagem (caixas) para NF.
 * Aditiva: não mexe em vendas flat existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->unsignedInteger('n_caixas')->nullable()->after('observacao');
            $table->unsignedInteger('rolos_por_caixa')->nullable()->after('n_caixas');
            $table->string('especie_volume', 30)->nullable()->after('rolos_por_caixa');
        });

        Schema::create('venda_item_volumes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venda_item_id')->constrained('venda_itens')->cascadeOnDelete();
            $table->foreignId('estoque_volume_id')->constrained('estoque_volumes');
            $table->decimal('qtde', 18, 6); // eco etiquetas do volume no momento
            $table->timestamps();

            $table->unique('estoque_volume_id');
            $table->index('venda_item_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venda_item_volumes');
        Schema::table('vendas', function (Blueprint $table) {
            $table->dropColumn(['n_caixas', 'rolos_por_caixa', 'especie_volume']);
        });
    }
};
