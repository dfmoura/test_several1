<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BL-041 / ADR-017 emenda — etiqueta SuperFrete assíncrona (job + readiness).
 * Aditiva: não altera frete_etiqueta_id/status/tracking existentes.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            if (! Schema::hasColumn('vendas', 'frete_etiqueta_job')) {
                $table->string('frete_etiqueta_job', 20)->nullable()->after('frete_tracking');
            }
            if (! Schema::hasColumn('vendas', 'frete_etiqueta_erro')) {
                $table->string('frete_etiqueta_erro', 255)->nullable()->after('frete_etiqueta_job');
            }
            if (! Schema::hasColumn('vendas', 'frete_etiqueta_job_em')) {
                $table->timestamp('frete_etiqueta_job_em')->nullable()->after('frete_etiqueta_erro');
            }
            if (! Schema::hasColumn('vendas', 'frete_etiqueta_print_url')) {
                $table->string('frete_etiqueta_print_url', 512)->nullable()->after('frete_etiqueta_job_em');
            }
        });
    }

    public function down(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $cols = [];
            foreach ([
                'frete_etiqueta_job',
                'frete_etiqueta_erro',
                'frete_etiqueta_job_em',
                'frete_etiqueta_print_url',
            ] as $col) {
                if (Schema::hasColumn('vendas', $col)) {
                    $cols[] = $col;
                }
            }
            if ($cols !== []) {
                $table->dropColumn($cols);
            }
        });
    }
};
