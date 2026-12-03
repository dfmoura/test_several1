<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('vendas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->foreignId('parceiro_id')->constrained('parceiros');
            $table->string('status', 20)->default('RASCUNHO'); // RASCUNHO|CONFIRMADA|CANCELADA|FATURADA
            $table->decimal('total', 18, 2)->default(0);
            $table->string('observacao')->nullable();
            $table->timestamp('confirmado_em')->nullable();
            $table->foreignId('confirmado_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('cancelado_em')->nullable();
            $table->foreignId('cancelado_by')->nullable()->constrained('users')->nullOnDelete();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['status', 'created_at']);
        });

        Schema::create('venda_itens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('venda_id')->constrained('vendas')->cascadeOnDelete();
            $table->unsignedInteger('n_item');
            $table->foreignId('produto_id')->constrained('produtos');
            $table->decimal('qtde', 18, 6);
            $table->decimal('preco_unitario', 18, 6);
            $table->decimal('total', 18, 2);
            $table->timestamps();

            $table->unique(['venda_id', 'n_item']);
            $table->index(['produto_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('venda_itens');
        Schema::dropIfExists('vendas');
    }
};
