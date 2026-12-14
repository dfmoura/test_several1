<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfse_sync_estado', function (Blueprint $table) {
            $table->id();
            $table->string('ultimo_nsu', 24)->default('0');
            $table->string('sync_mensagem', 500)->nullable();
            $table->timestamp('ultima_sync_em')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfse_sync_estado');
    }
};
