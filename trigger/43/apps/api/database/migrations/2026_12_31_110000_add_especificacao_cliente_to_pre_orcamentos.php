<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * O que o cliente informou no WhatsApp: quantidade como ele disse, material,
 * cores e acabamento. O comercial confirma a especificação de fábrica no ORC.
 * ADR: docs/ADR_WHATSAPP_ATENDIMENTO.md
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('pre_orcamentos', function (Blueprint $table) {
            $table->unsignedInteger('quantidade')->nullable()->after('altura_mm');
            $table->string('quantidade_unidade', 16)->nullable()->after('quantidade');
            $table->string('quantidade_texto', 80)->nullable()->after('quantidade_unidade');
            $table->string('material', 16)->nullable()->after('quantidade_texto');
            $table->unsignedSmallInteger('cores')->nullable()->after('material');
            $table->boolean('acabamento')->nullable()->after('cores');
            $table->string('acabamento_texto', 180)->nullable()->after('acabamento');
        });
    }

    public function down(): void
    {
        Schema::table('pre_orcamentos', function (Blueprint $table) {
            $table->dropColumn([
                'quantidade', 'quantidade_unidade', 'quantidade_texto',
                'material', 'cores', 'acabamento', 'acabamento_texto',
            ]);
        });
    }
};
