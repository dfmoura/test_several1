<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('estoque_volumes', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->foreignId('produto_id')->constrained('produtos');
            $table->decimal('qtde', 18, 6);
            $table->string('status', 20)->default('DISPONIVEL'); // DISPONIVEL | BAIXADO
            $table->foreignId('documento_entrada_id')->nullable()->constrained('documentos_entrada')->nullOnDelete();
            $table->unsignedInteger('n_item')->nullable();
            $table->foreignId('estoque_movimento_id')->nullable()->constrained('estoque_movimentos')->nullOnDelete();
            $table->string('observacao')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['produto_id', 'status']);
            $table->index(['documento_entrada_id', 'n_item']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('estoque_volumes');
    }
};
