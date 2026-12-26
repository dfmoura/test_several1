<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Protocolo SEFAZ da remessa de conserto. Sem FAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orc_faca_amolacoes', function (Blueprint $table) {
            $table->string('remessa_protocolo', 20)->nullable()->after('remessa_chave');
        });
    }

    public function down(): void
    {
        Schema::table('orc_faca_amolacoes', function (Blueprint $table) {
            $table->dropColumn('remessa_protocolo');
        });
    }
};
