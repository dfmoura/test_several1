<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1b — ADR_PERFIL_FISCAL_OPERACAO: IPI + base legal ICMS no perfil de saída.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('perfis_fiscais', function (Blueprint $table) {
            $table->string('cst_ipi', 2)->nullable()->after('p_cofins');
            $table->string('c_enq', 3)->nullable()->after('cst_ipi');
            $table->decimal('p_ipi', 19, 4)->nullable()->after('c_enq');
            $table->string('base_legal_icms', 500)->nullable()->after('p_ipi');
        });
    }

    public function down(): void
    {
        Schema::table('perfis_fiscais', function (Blueprint $table) {
            $table->dropColumn(['cst_ipi', 'c_enq', 'p_ipi', 'base_legal_icms']);
        });
    }
};
