<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-030: campos do Simples “puro” para a NF-e a partir de 01/03/2027.
 * Sem seed de alíquota. CRT 1 atual continua emitindo em janeiro e fevereiro.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('setups_fiscais', function (Blueprint $table) {
            $table->char('c_ativ_sn', 2)->nullable()->after('aliquota_cbs');
            $table->decimal('aliquota_ibs_sn', 7, 4)->nullable()->after('c_ativ_sn');
            $table->decimal('aliquota_cbs_sn', 7, 4)->nullable()->after('aliquota_ibs_sn');
        });
    }

    public function down(): void
    {
        Schema::table('setups_fiscais', function (Blueprint $table) {
            $table->dropColumn(['c_ativ_sn', 'aliquota_ibs_sn', 'aliquota_cbs_sn']);
        });
    }
};
