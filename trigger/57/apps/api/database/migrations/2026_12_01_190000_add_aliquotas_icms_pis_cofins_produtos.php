<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Alíquotas opcionais de saída (CRT 3). Nullable — não apaga SKUs.
 * Limpa só o default legado UI (CST 07 sem alíquota) para o resolver
 * escolher 07 (Simples) ou 01 (CRT 3) conforme a empresa.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->decimal('aliquota_icms', 7, 4)->nullable()->after('cst_cofins');
            $table->decimal('aliquota_pis', 7, 4)->nullable()->after('aliquota_icms');
            $table->decimal('aliquota_cofins', 7, 4)->nullable()->after('aliquota_pis');
        });

        // Cadastro legado do form (sempre 07): vira null → default por CRT na emissão.
        DB::table('produtos')->where('cst_pis', '07')->whereNull('aliquota_pis')->update(['cst_pis' => null]);
        DB::table('produtos')->where('cst_cofins', '07')->whereNull('aliquota_cofins')->update(['cst_cofins' => null]);
    }

    public function down(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->dropColumn(['aliquota_icms', 'aliquota_pis', 'aliquota_cofins']);
        });
    }
};
