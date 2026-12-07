<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR_016 / BL-026 — catálogo de modelos comerciais + FK opcional no SKU.
 * Aditivo: produtos existentes permanecem com modelo_id = null.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('modelos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 40)->unique();
            $table->string('nome');
            $table->string('nome_normalizado', 255)->unique();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::table('produtos', function (Blueprint $table) {
            $table->foreignId('modelo_id')
                ->nullable()
                ->after('descricao')
                ->constrained('modelos')
                ->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('modelo_id');
        });
        Schema::dropIfExists('modelos');
    }
};
