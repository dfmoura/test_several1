<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BL-040 / ADR-017 emenda — frete TERCEIROS manual (sem cotação SuperFrete).
 * Aditiva: vendas existentes → SUPERFRETE (comportamento histórico preservado).
 * Nota: BL-039 = MFA TOTP (ADR-019); este frete manual é BL-040.
 * Idempotente: tolera DB onde a fatia já foi aplicada sob nome antigo.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            if (! Schema::hasColumn('vendas', 'frete_origem')) {
                $table->string('frete_origem', 20)->nullable()->after('frete_valor');
            }
            if (! Schema::hasColumn('vendas', 'frete_transportador_parceiro_id')) {
                $table->unsignedBigInteger('frete_transportador_parceiro_id')->nullable()->after('frete_transportadora');
            }
            if (! Schema::hasColumn('vendas', 'frete_transportador_cnpj')) {
                $table->string('frete_transportador_cnpj', 14)->nullable()->after('frete_transportador_parceiro_id');
            }
        });

        // Histórico: qualquer frete já cotado (ou rascunho TERCEIROS) = SuperFrete.
        DB::table('vendas')->whereNull('frete_origem')->update(['frete_origem' => 'SUPERFRETE']);
    }

    public function down(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $cols = [];
            foreach (['frete_origem', 'frete_transportador_parceiro_id', 'frete_transportador_cnpj'] as $col) {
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
