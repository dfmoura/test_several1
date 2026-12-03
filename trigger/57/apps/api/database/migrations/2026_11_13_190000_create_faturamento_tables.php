<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('faturamentos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->foreignId('venda_id')->constrained('vendas');
            $table->index(['venda_id', 'status']);
            $table->foreignId('parceiro_id')->constrained('parceiros');
            $table->string('status', 20)->default('CONFIRMADO'); // CONFIRMADO|ESTORNADO
            $table->decimal('total', 18, 2);
            $table->unsignedSmallInteger('parcelas')->default(1);
            $table->unsignedSmallInteger('dias_primeira')->default(0);
            $table->string('natureza_gerencial', 20)->default('1.01.02');
            $table->timestamp('confirmado_em')->nullable();
            $table->foreignId('confirmado_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('estornado_em')->nullable();
            $table->foreignId('estornado_by')->nullable()->constrained('users')->nullOnDelete();
            $table->string('motivo_estorno')->nullable();
            $table->timestamps();
        });

        Schema::create('titulos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->foreignId('faturamento_id')->constrained('faturamentos');
            $table->foreignId('parceiro_id')->constrained('parceiros');
            $table->string('origem', 20)->default('FATURA');
            $table->unsignedSmallInteger('parcela')->default(1);
            $table->unsignedSmallInteger('parcelas_total')->default(1);
            $table->decimal('valor', 18, 2);
            $table->date('vencimento');
            $table->string('status', 20)->default('ABERTO'); // ABERTO|BAIXADO|CANCELADO
            $table->timestamp('baixado_em')->nullable();
            $table->timestamps();

            $table->index(['status', 'vencimento']);
        });

        Schema::create('documentos_fiscais_saida', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->foreignId('faturamento_id')->unique()->constrained('faturamentos');
            $table->string('tipo', 10)->default('NFE');
            $table->string('status', 20)->default('PLANEJADO'); // PLANEJADO|STUB|AUTORIZADO|REJEITADO|CANCELADO
            $table->string('ambiente', 20)->default('local');
            $table->string('chave_acesso', 44)->nullable();
            $table->unsignedInteger('numero')->nullable();
            $table->unsignedSmallInteger('serie')->nullable();
            $table->json('payload_preview')->nullable();
            $table->timestamp('autorizado_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos_fiscais_saida');
        Schema::dropIfExists('titulos');
        Schema::dropIfExists('faturamentos');
    }
};
