<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-019 — MFA TOTP opt-in. Colunas nullable: usuários existentes intactos.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->text('mfa_secret_cipher')->nullable()->after('remember_token');
            $table->timestamp('mfa_enabled_at')->nullable()->after('mfa_secret_cipher');
            $table->json('mfa_recovery_hashes')->nullable()->after('mfa_enabled_at');
        });
    }

    public function down(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->dropColumn(['mfa_secret_cipher', 'mfa_enabled_at', 'mfa_recovery_hashes']);
        });
    }
};
