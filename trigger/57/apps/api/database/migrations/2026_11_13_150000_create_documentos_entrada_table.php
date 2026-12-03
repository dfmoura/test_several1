<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('documentos_entrada', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->string('tipo', 10); // NFE | NFSE
            $table->string('chave', 44)->nullable()->unique();
            $table->string('status', 20)->default('NA_CAIXA');
            // NA_CAIXA | EM_CONFERENCIA | LANCADO | IGNORADO
            $table->string('origem', 20)->default('UPLOAD'); // UPLOAD | DFE
            $table->string('numero')->nullable();
            $table->string('serie')->nullable();
            $table->timestamp('emitido_em')->nullable();
            $table->string('emitente_cnpj', 14)->nullable();
            $table->string('emitente_nome')->nullable();
            $table->string('destinatario_cnpj', 14)->nullable();
            $table->decimal('valor_total', 15, 2)->nullable();
            $table->string('xml_path')->nullable();
            $table->json('preview')->nullable();
            $table->json('warnings')->nullable();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();

            $table->index(['tipo', 'status']);
            $table->index('emitente_cnpj');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('documentos_entrada');
    }
};
