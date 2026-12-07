<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BL-043 — cofre de credenciais SuperFrete / Inter (aditivo; .env continua válido).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('integracao_credenciais', function (Blueprint $table) {
            $table->id();
            $table->string('provedor', 32)->unique(); // SUPERFRETE | INTER_COBRANCA
            $table->string('driver', 16)->default('sandbox'); // fake | sandbox | production
            $table->boolean('implantado')->default(false);
            $table->text('payload_cipher')->nullable();
            $table->json('meta')->nullable();
            $table->foreignId('updated_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('integracao_credenciais');
    }
};
