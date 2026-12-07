<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BL-032…034 / ADR-018 — checkout público + pré-recebimento Inter.
 * Aditiva: vendas existentes → cobranca_status=DISPENSADA (faturar como antes).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->string('cobranca_status', 20)->default('DISPENSADA')->after('frete_tracking');
            $table->string('cobranca_codigo_solicitacao', 64)->nullable()->after('cobranca_status');
            $table->string('cobranca_txid', 64)->nullable()->after('cobranca_codigo_solicitacao');
            $table->decimal('cobranca_valor', 18, 2)->nullable()->after('cobranca_txid');
            $table->text('cobranca_pix_copia_cola')->nullable()->after('cobranca_valor');
            $table->string('cobranca_linha_digitavel', 80)->nullable()->after('cobranca_pix_copia_cola');
            $table->string('cobranca_qr_url', 500)->nullable()->after('cobranca_linha_digitavel');
            $table->timestamp('cobranca_emitida_em')->nullable()->after('cobranca_qr_url');
            $table->timestamp('cobranca_paga_em')->nullable()->after('cobranca_emitida_em');
            $table->json('cobranca_payload_json')->nullable()->after('cobranca_paga_em');

            $table->string('checkout_frete_token', 64)->nullable()->after('cobranca_payload_json');
            $table->json('checkout_frete_opcoes_json')->nullable()->after('checkout_frete_token');
            $table->timestamp('checkout_frete_expira_em')->nullable()->after('checkout_frete_opcoes_json');

            $table->string('checkout_cobranca_token', 64)->nullable()->after('checkout_frete_expira_em');
            $table->timestamp('checkout_cobranca_expira_em')->nullable()->after('checkout_cobranca_token');
        });
    }

    public function down(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->dropColumn([
                'cobranca_status',
                'cobranca_codigo_solicitacao',
                'cobranca_txid',
                'cobranca_valor',
                'cobranca_pix_copia_cola',
                'cobranca_linha_digitavel',
                'cobranca_qr_url',
                'cobranca_emitida_em',
                'cobranca_paga_em',
                'cobranca_payload_json',
                'checkout_frete_token',
                'checkout_frete_opcoes_json',
                'checkout_frete_expira_em',
                'checkout_cobranca_token',
                'checkout_cobranca_expira_em',
            ]);
        });
    }
};
