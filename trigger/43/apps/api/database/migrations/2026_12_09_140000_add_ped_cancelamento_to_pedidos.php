<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR_PED_CANCELAMENTO — PED LIBERADO pode ser cancelado (motivo + quem + quando).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->string('motivo_cancelamento', 255)->nullable()->after('observacao');
            $table->timestamp('cancelado_em')->nullable()->after('motivo_cancelamento');
            $table->foreignId('cancelado_por')->nullable()->after('cancelado_em')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('pedidos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('cancelado_por');
            $table->dropColumn(['motivo_cancelamento', 'cancelado_em']);
        });
    }
};
