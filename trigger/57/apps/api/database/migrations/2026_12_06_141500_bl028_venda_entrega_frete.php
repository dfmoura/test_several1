<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * BL-028…031 / ADR-017 — tipo de entrega + snapshot frete SuperFrete.
 * Aditiva: default RETIRAR = comportamento histórico (sem frete na NF).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->string('tipo_entrega', 20)->default('RETIRAR')->after('especie_volume');
            $table->decimal('frete_valor', 18, 2)->default(0)->after('tipo_entrega');
            $table->unsignedSmallInteger('frete_servico_id')->nullable()->after('frete_valor');
            $table->string('frete_servico_nome', 80)->nullable()->after('frete_servico_id');
            $table->string('frete_transportadora', 100)->nullable()->after('frete_servico_nome');
            $table->unsignedSmallInteger('frete_prazo_dias')->nullable()->after('frete_transportadora');
            $table->decimal('frete_altura', 8, 2)->nullable()->after('frete_prazo_dias');
            $table->decimal('frete_largura', 8, 2)->nullable()->after('frete_altura');
            $table->decimal('frete_comprimento', 8, 2)->nullable()->after('frete_largura');
            $table->decimal('frete_peso_kg', 10, 3)->nullable()->after('frete_comprimento');
            $table->json('frete_cotacao_json')->nullable()->after('frete_peso_kg');
            $table->string('frete_etiqueta_id', 64)->nullable()->after('frete_cotacao_json');
            $table->string('frete_etiqueta_status', 20)->nullable()->after('frete_etiqueta_id');
            $table->string('frete_tracking', 64)->nullable()->after('frete_etiqueta_status');
        });
    }

    public function down(): void
    {
        Schema::table('vendas', function (Blueprint $table) {
            $table->dropColumn([
                'tipo_entrega',
                'frete_valor',
                'frete_servico_id',
                'frete_servico_nome',
                'frete_transportadora',
                'frete_prazo_dias',
                'frete_altura',
                'frete_largura',
                'frete_comprimento',
                'frete_peso_kg',
                'frete_cotacao_json',
                'frete_etiqueta_id',
                'frete_etiqueta_status',
                'frete_tracking',
            ]);
        });
    }
};
