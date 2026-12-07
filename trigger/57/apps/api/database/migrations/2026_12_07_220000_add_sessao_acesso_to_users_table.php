<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Claim de sessão exclusiva (ADR_020) — colunas nullable; não mexe em dados existentes.
 * sessao_id = ID da sessão Laravel viva; sessao_visto_em = idle / assento.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('sessao_id', 128)->nullable()->after('remember_token');
            $table->timestamp('sessao_visto_em')->nullable()->after('sessao_id')->index();
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['sessao_id', 'sessao_visto_em']);
        });
    }
};
