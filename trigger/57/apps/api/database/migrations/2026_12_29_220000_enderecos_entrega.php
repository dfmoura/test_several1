<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * ADR-024 — aditiva: endereços de entrega alternativos do cliente e cópia na venda.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('parceiro_enderecos_entrega', function (Blueprint $table) {
            $table->id();
            $table->foreignId('parceiro_id')->constrained('parceiros')->cascadeOnDelete();
            $table->string('apelido', 60);
            $table->string('recebedor', 60)->nullable();
            $table->string('telefone', 30)->nullable();
            $table->string('cep', 8);
            $table->string('logradouro');
            $table->string('numero', 20);
            $table->string('complemento')->nullable();
            $table->string('bairro');
            $table->string('municipio');
            $table->string('municipio_ibge', 7);
            $table->string('uf', 2);
            $table->boolean('preferido')->default(false);
            $table->timestamps();
        });

        Schema::table('vendas', function (Blueprint $table) {
            $table->json('endereco_entrega_json')->nullable()->after('tipo_entrega');
        });
    }

    public function down(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->dropColumn('endereco_entrega_json');
        });
        Schema::dropIfExists('parceiro_enderecos_entrega');
    }
};
