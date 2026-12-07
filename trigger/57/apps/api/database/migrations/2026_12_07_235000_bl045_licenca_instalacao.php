<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Licença/mensalidade da instalação (ADR-021 / BL-045) — aditivo, sem wipe.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('licenca_catalogos', function (Blueprint $table) {
            $table->id();
            $table->decimal('valor_mensalidade', 12, 2)->default(200.00);
            $table->decimal('valor_implantacao', 12, 2)->default(500.00);
            $table->string('ciclo', 24)->default('MONTHLY');
            $table->string('descricao_mensalidade', 255)->default('Mensalidade LITERP');
            $table->string('descricao_implantacao', 255)->default('Implantação LITERP');
            $table->boolean('implantacao_cobrada')->default(false);
            $table->foreignId('atualizado_por_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('licenca_estados', function (Blueprint $table) {
            $table->id();
            $table->timestamp('primeiro_login_em')->nullable();
            $table->date('ciclo_inicio')->nullable();
            $table->date('ciclo_fim')->nullable();
            $table->timestamps();
        });

        Schema::create('licenca_verbas', function (Blueprint $table) {
            $table->id();
            $table->string('descricao', 255);
            $table->decimal('valor', 12, 2);
            $table->boolean('pendente')->default(true);
            $table->foreignId('incluida_em_fatura_id')->nullable();
            $table->foreignId('criado_por_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('licenca_faturas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 32)->unique();
            $table->string('competencia', 7)->nullable(); // YYYY-MM
            $table->date('vencimento');
            $table->string('status', 24)->default('ABERTA'); // ABERTA|PAGA|CANCELADA
            $table->decimal('total', 12, 2);
            $table->boolean('inclui_implantacao')->default(false);
            $table->string('inter_codigo_solicitacao', 64)->nullable()->index();
            $table->string('inter_txid', 128)->nullable();
            $table->text('pix_copia_cola')->nullable();
            $table->string('linha_digitavel', 128)->nullable();
            $table->text('qr_url')->nullable();
            $table->longText('pix_qr_base64')->nullable();
            $table->timestamp('emitida_em')->nullable();
            $table->timestamp('paga_em')->nullable();
            $table->json('payload_json')->nullable();
            $table->foreignId('criado_por_user_id')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });

        Schema::create('licenca_fatura_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('licenca_fatura_id')->constrained('licenca_faturas')->cascadeOnDelete();
            $table->string('tipo', 24); // MENSALIDADE|IMPLANTACAO|VERBA
            $table->string('descricao', 255);
            $table->decimal('valor', 12, 2);
            $table->unsignedSmallInteger('ordem')->default(0);
            $table->timestamps();
        });

        Schema::table('licenca_verbas', function (Blueprint $table) {
            $table->foreign('incluida_em_fatura_id')
                ->references('id')
                ->on('licenca_faturas')
                ->nullOnDelete();
        });

        Schema::create('licenca_integracao_inter', function (Blueprint $table) {
            $table->id();
            $table->string('conta_corrente', 32)->nullable();
            $table->text('client_id_cipher')->nullable();
            $table->text('client_secret_cipher')->nullable();
            $table->longText('cert_pem_cipher')->nullable();
            $table->longText('key_pem_cipher')->nullable();
            $table->string('ambiente', 16)->default('SANDBOX');
            $table->text('webhook_secret_cipher')->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licenca_fatura_itens');
        Schema::table('licenca_verbas', function (Blueprint $table) {
            $table->dropForeign(['incluida_em_fatura_id']);
        });
        Schema::dropIfExists('licenca_verbas');
        Schema::dropIfExists('licenca_faturas');
        Schema::dropIfExists('licenca_estados');
        Schema::dropIfExists('licenca_catalogos');
        Schema::dropIfExists('licenca_integracao_inter');
    }
};
