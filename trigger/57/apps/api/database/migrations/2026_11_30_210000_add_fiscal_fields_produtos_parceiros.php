<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Campos fiscais de produto (tributação + Reforma CBS) e destinatário/parceiro.
 * Defaults de emissão permanecem os atuais do lite (CSOSN 102 / CST 00 / PIS-COFINS 07).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->string('gtin', 14)->nullable()->after('origem');
            $table->string('cfop_saida_padrao', 8)->nullable()->after('gtin');
            $table->string('csosn', 8)->nullable()->after('cfop_saida_padrao');
            $table->string('cst_icms', 8)->nullable()->after('csosn');
            $table->string('cst_pis', 8)->nullable()->after('cst_icms');
            $table->string('cst_cofins', 8)->nullable()->after('cst_pis');
            $table->string('cst_cbs', 8)->nullable()->after('cst_cofins');
            $table->string('cclass_trib', 16)->nullable()->after('cst_cbs');
            $table->decimal('aliquota_cbs', 7, 4)->nullable()->after('cclass_trib');
        });

        Schema::table('parceiros', function (Blueprint $table) {
            $table->string('finalidade', 30)->nullable()->after('ind_ie_dest');
            $table->boolean('consumidor_final')->default(false)->after('finalidade');
            $table->string('email_xml', 255)->nullable()->after('email');
            $table->string('suframa', 20)->nullable()->after('im');
            $table->string('regime', 30)->nullable()->after('suframa');
        });
    }

    public function down(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->dropColumn([
                'gtin',
                'cfop_saida_padrao',
                'csosn',
                'cst_icms',
                'cst_pis',
                'cst_cofins',
                'cst_cbs',
                'cclass_trib',
                'aliquota_cbs',
            ]);
        });

        Schema::table('parceiros', function (Blueprint $table) {
            $table->dropColumn([
                'finalidade',
                'consumidor_final',
                'email_xml',
                'suframa',
                'regime',
            ]);
        });
    }
};
