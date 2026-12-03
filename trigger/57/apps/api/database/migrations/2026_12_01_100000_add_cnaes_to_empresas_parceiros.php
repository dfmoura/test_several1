<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * CNAE principal + secundários (JSON) no padrão BrasilAPI / trigger/43.
 * QSA permanece só na consulta — não é persistido (LGPD + dado volátil).
 * Idempotente: só adiciona colunas que ainda não existem.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            if (! Schema::hasColumn('empresas', 'cnae_descricao')) {
                $table->string('cnae_descricao')->nullable()->after('cnae');
            }
            if (! Schema::hasColumn('empresas', 'cnaes_secundarios')) {
                $after = Schema::hasColumn('empresas', 'cnae_descricao') ? 'cnae_descricao' : 'cnae';
                $table->json('cnaes_secundarios')->nullable()->after($after);
            }
        });

        Schema::table('parceiros', function (Blueprint $table) {
            if (! Schema::hasColumn('parceiros', 'cnae')) {
                $after = Schema::hasColumn('parceiros', 'regime') ? 'regime' : 'im';
                $table->string('cnae', 10)->nullable()->after($after);
            }
            if (! Schema::hasColumn('parceiros', 'cnae_descricao')) {
                $after = Schema::hasColumn('parceiros', 'cnae') ? 'cnae' : 'regime';
                $table->string('cnae_descricao')->nullable()->after($after);
            }
            if (! Schema::hasColumn('parceiros', 'cnaes_secundarios')) {
                $after = Schema::hasColumn('parceiros', 'cnae_descricao')
                    ? 'cnae_descricao'
                    : (Schema::hasColumn('parceiros', 'cnae') ? 'cnae' : 'regime');
                $table->json('cnaes_secundarios')->nullable()->after($after);
            }
        });
    }

    public function down(): void
    {
        Schema::table('empresas', function (Blueprint $table) {
            $drop = array_values(array_filter(
                ['cnae_descricao', 'cnaes_secundarios'],
                fn (string $c) => Schema::hasColumn('empresas', $c),
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });

        Schema::table('parceiros', function (Blueprint $table) {
            $drop = array_values(array_filter(
                ['cnae', 'cnae_descricao', 'cnaes_secundarios'],
                fn (string $c) => Schema::hasColumn('parceiros', $c),
            ));
            if ($drop !== []) {
                $table->dropColumn($drop);
            }
        });
    }
};
