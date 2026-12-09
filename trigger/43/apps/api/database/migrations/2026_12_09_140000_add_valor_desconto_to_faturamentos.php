<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR_DESCONTO_DOCUMENTO_ORC_PED_FAT — desconto do documento no FAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('faturamentos', function (Blueprint $table) {
            $table->decimal('valor_desconto', 15, 2)
                ->default(0)
                ->after('valor_bruto');
        });
    }

    public function down(): void
    {
        Schema::table('faturamentos', function (Blueprint $table) {
            $table->dropColumn('valor_desconto');
        });
    }
};
