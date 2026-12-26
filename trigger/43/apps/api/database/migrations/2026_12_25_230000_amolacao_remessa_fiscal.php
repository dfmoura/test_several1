<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Remessa de conserto no ciclo de amolação. Sem FAT, estoque ou título.
 * Norma: docs/ADR_FACA_AMOLACAO.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('orc_faca_amolacoes', function (Blueprint $table) {
            $table->foreignId('parceiro_id')->nullable()->after('prestador')->constrained('parceiros')->nullOnDelete();
            $table->date('remessa_emitida_em')->nullable()->after('remessa_nf_numero');
            $table->string('remessa_chave', 44)->nullable()->after('remessa_emitida_em');
            $table->unsignedInteger('remessa_serie')->nullable()->after('remessa_chave');
            $table->string('remessa_status', 20)->nullable()->after('remessa_serie');
            $table->string('remessa_xml_path', 255)->nullable()->after('remessa_status');
            $table->string('remessa_ncm', 8)->nullable()->after('remessa_xml_path');
            $table->decimal('remessa_valor', 15, 2)->nullable()->after('remessa_ncm');
        });
    }

    public function down(): void
    {
        Schema::table('orc_faca_amolacoes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('parceiro_id');
            $table->dropColumn([
                'remessa_emitida_em',
                'remessa_chave',
                'remessa_serie',
                'remessa_status',
                'remessa_xml_path',
                'remessa_ncm',
                'remessa_valor',
            ]);
        });
    }
};
