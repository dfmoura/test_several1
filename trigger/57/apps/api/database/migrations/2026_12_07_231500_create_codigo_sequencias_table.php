<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Sequências de códigos operacionais (VEN/FAT/…) — aditivo, sem alterar dados existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('codigo_sequencias', function (Blueprint $table): void {
            $table->string('escopo', 40)->primary();
            $table->unsignedBigInteger('proximo')->default(1);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('codigo_sequencias');
    }
};
