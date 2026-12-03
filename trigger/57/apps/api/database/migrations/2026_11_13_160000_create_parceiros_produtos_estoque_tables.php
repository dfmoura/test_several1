<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parceiros', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 20)->unique();
            $table->string('papel', 20); // FORNECEDOR | CLIENTE | AMBOS
            $table->string('documento', 14)->unique();
            $table->string('nome');
            $table->string('nome_fantasia')->nullable();
            $table->string('ie', 30)->nullable();
            $table->string('im', 30)->nullable();
            $table->string('email')->nullable();
            $table->string('telefone', 30)->nullable();
            $table->string('cep', 8)->nullable();
            $table->string('logradouro')->nullable();
            $table->string('numero', 20)->nullable();
            $table->string('complemento')->nullable();
            $table->string('bairro')->nullable();
            $table->string('municipio')->nullable();
            $table->string('municipio_ibge', 7)->nullable();
            $table->char('uf', 2)->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('produtos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 40)->unique();
            $table->string('descricao');
            $table->string('ncm', 8)->nullable();
            $table->string('cest', 10)->nullable();
            $table->string('unidade_comercial', 10)->default('UN');
            $table->string('unidade_interna', 10)->default('UN');
            $table->decimal('fator_conversao', 18, 6)->default(1);
            $table->unsignedTinyInteger('origem')->default(0);
            $table->boolean('estoqueavel')->default(true);
            $table->boolean('ativo')->default(true);
            $table->timestamps();
            $table->softDeletes();
        });

        Schema::create('produto_fornecedor_codigos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parceiro_id')->constrained('parceiros');
            $table->foreignId('produto_id')->constrained('produtos');
            $table->string('c_prod', 60);
            $table->timestamps();
            $table->unique(['parceiro_id', 'c_prod']);
        });

        Schema::create('estoque_saldos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('produto_id')->unique()->constrained('produtos');
            $table->decimal('qtde', 18, 6)->default(0);
            $table->decimal('custo_medio', 18, 6)->default(0);
            $table->timestamps();
        });

        Schema::create('estoque_movimentos', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->string('tipo', 30); // ENTRADA_COMPRA | SAIDA_VENDA | AJUSTE
            $table->foreignId('produto_id')->constrained('produtos');
            $table->decimal('qtde', 18, 6);
            $table->decimal('custo_unitario', 18, 6)->default(0);
            $table->foreignId('documento_entrada_id')->nullable()->constrained('documentos_entrada');
            $table->unsignedInteger('n_item')->nullable();
            $table->string('observacao')->nullable();
            $table->foreignId('created_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->unique(['documento_entrada_id', 'n_item']);
            $table->index(['produto_id', 'created_at']);
        });

        Schema::table('documentos_entrada', function (Blueprint $table) {
            $table->foreignId('parceiro_id')->nullable()->after('uploaded_by')->constrained('parceiros')->nullOnDelete();
            $table->timestamp('confirmado_em')->nullable()->after('parceiro_id');
            $table->foreignId('confirmado_by')->nullable()->after('confirmado_em')->constrained('users')->nullOnDelete();
        });
    }

    public function down(): void
    {
        Schema::table('documentos_entrada', function (Blueprint $table) {
            $table->dropConstrainedForeignId('confirmado_by');
            $table->dropColumn('confirmado_em');
            $table->dropConstrainedForeignId('parceiro_id');
        });
        Schema::dropIfExists('estoque_movimentos');
        Schema::dropIfExists('estoque_saldos');
        Schema::dropIfExists('produto_fornecedor_codigos');
        Schema::dropIfExists('produtos');
        Schema::dropIfExists('parceiros');
    }
};
