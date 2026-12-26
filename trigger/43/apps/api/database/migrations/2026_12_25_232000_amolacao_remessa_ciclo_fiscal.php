<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Ciclo da NF-e de remessa: autorização, XML e cancelamento. Sem FAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orc_faca_amolacoes', function (Blueprint $table) {
            $table->timestamp('remessa_autorizada_em')->nullable()->after('remessa_status');
            $table->timestamp('remessa_cancelada_em')->nullable()->after('remessa_autorizada_em');
            $table->string('remessa_cancel_protocolo', 20)->nullable()->after('remessa_cancelada_em');
            $table->string('remessa_cancel_justificativa', 255)->nullable()->after('remessa_cancel_protocolo');
        });
    }

    public function down(): void
    {
        Schema::table('orc_faca_amolacoes', function (Blueprint $table) {
            $table->dropColumn([
                'remessa_autorizada_em',
                'remessa_cancelada_em',
                'remessa_cancel_protocolo',
                'remessa_cancel_justificativa',
            ]);
        });
    }
};
