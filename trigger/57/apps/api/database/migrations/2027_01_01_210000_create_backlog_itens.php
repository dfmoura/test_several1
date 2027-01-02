<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Backlog operacional da instalação (ADR-031).
 * Tela só leitura; escrita só por comando Artisan.
 * Permissão backlog.ler entra no catálogo — ADMIN herda sem depender de seed (nuvem).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('backlog_itens', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 16)->unique();
            $table->string('demanda', 500);
            $table->timestamp('iniciado_em');
            $table->timestamp('concluido_em')->nullable();
            $table->timestamps();

            $table->index('iniciado_em');
            $table->index('concluido_em');
        });

        if (Schema::hasTable('permissions')) {
            $agora = now();
            $existe = DB::table('permissions')->where('codigo', 'backlog.ler')->exists();
            if (! $existe) {
                DB::table('permissions')->insert([
                    'codigo' => 'backlog.ler',
                    'descricao' => 'Consultar backlog de demandas',
                    'created_at' => $agora,
                    'updated_at' => $agora,
                ]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('backlog_itens');

        if (Schema::hasTable('permissions')) {
            $id = DB::table('permissions')->where('codigo', 'backlog.ler')->value('id');
            if ($id !== null && Schema::hasTable('permission_role')) {
                DB::table('permission_role')->where('permission_id', $id)->delete();
            }
            DB::table('permissions')->where('codigo', 'backlog.ler')->delete();
        }
    }
};
