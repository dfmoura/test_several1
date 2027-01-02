<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-023 — aditiva: reserva um recebimento do extrato para uma venda ainda não faturada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('financeiro_movimentos', function (Blueprint $table) {
            $table->foreignId('venda_id')->nullable()->after('natureza_id')
                ->constrained('vendas')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('financeiro_movimentos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('venda_id');
        });
    }
};
