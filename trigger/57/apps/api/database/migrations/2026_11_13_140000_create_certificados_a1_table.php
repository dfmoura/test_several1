<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificados_a1', function (Blueprint $table) {
            $table->id();
            $table->longText('pfx_cipher');
            $table->text('senha_cipher');
            $table->string('arquivo_nome')->nullable();
            $table->unsignedInteger('tamanho_bytes')->default(0);
            $table->string('subject_cn')->nullable();
            $table->string('issuer_cn')->nullable();
            $table->string('serial')->nullable();
            $table->string('fingerprint_sha256', 64)->nullable();
            $table->string('cnpj_certificado', 14)->nullable();
            $table->timestamp('valido_de')->nullable();
            $table->timestamp('valido_ate')->nullable();
            $table->boolean('tem_cadeia')->default(false);
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('uploaded_at')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('certificados_a1');
    }
};
