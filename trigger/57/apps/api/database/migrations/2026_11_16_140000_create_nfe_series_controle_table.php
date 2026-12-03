<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('nfe_series_controle', function (Blueprint $table) {
            $table->id();
            $table->unsignedSmallInteger('serie')->default(1);
            $table->unsignedInteger('ultimo_numero')->default(0);
            $table->timestamps();
            $table->unique(['serie']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('nfe_series_controle');
    }
};
