<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Fase 1 — ADR_PERFIL_FISCAL_OPERACAO.
 * operacoes_fiscais + perfis_fiscais (EMP, vigência) · grupo_tributario no SKU.
 * ≠ naturezas_gerenciais (NAT) · ≠ produto_grupos.natureza.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('operacoes_fiscais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->string('codigo', 16);
            $table->string('nome', 120);
            /** @see App\Models\OperacaoFiscal::FINALIDADES */
            $table->string('finalidade', 16);
            $table->string('nat_op', 60);
            $table->string('cfop_interno', 4);
            $table->string('cfop_interestadual', 4);
            $table->boolean('ativo')->default(true);
            $table->timestamps();
            $table->softDeletes();

            $table->unique(['empresa_id', 'codigo']);
            $table->index(['empresa_id', 'finalidade', 'ativo']);
        });

        Schema::create('perfis_fiscais', function (Blueprint $table) {
            $table->id();
            $table->foreignId('empresa_id')->constrained('empresas')->cascadeOnDelete();
            $table->foreignId('operacao_fiscal_id')->constrained('operacoes_fiscais')->cascadeOnDelete();
            $table->date('vigencia_inicio');
            $table->date('vigencia_fim')->nullable();
            $table->boolean('ativo')->default(true);
            /** CRTs aos quais a linha se aplica, ex. [1,4] ou [3]. */
            $table->json('aplica_crt');
            $table->string('csosn', 4)->nullable();
            $table->string('cst_icms', 3)->nullable();
            $table->decimal('p_icms', 19, 4)->nullable();
            $table->unsignedTinyInteger('mod_bc')->nullable();
            $table->string('cst_pis', 2)->nullable();
            $table->decimal('p_pis', 19, 4)->nullable();
            $table->string('cst_cofins', 2)->nullable();
            $table->decimal('p_cofins', 19, 4)->nullable();
            /** Null = default da operação; preenchido = exceção por grupo. */
            $table->string('grupo_tributario', 32)->nullable();
            /** Null = default; 8 dígitos = exceção NCM. */
            $table->string('ncm', 8)->nullable();
            $table->timestamps();

            $table->index(['empresa_id', 'vigencia_inicio', 'vigencia_fim']);
            $table->index(['empresa_id', 'operacao_fiscal_id', 'ativo']);
            $table->index(['empresa_id', 'grupo_tributario']);
            $table->index(['empresa_id', 'ncm']);
        });

        Schema::table('produtos', function (Blueprint $table) {
            $table->string('grupo_tributario', 32)->nullable()->after('grupo');
            $table->index(['empresa_id', 'grupo_tributario']);
        });
    }

    public function down(): void
    {
        Schema::table('produtos', function (Blueprint $table) {
            $table->dropIndex(['empresa_id', 'grupo_tributario']);
            $table->dropColumn('grupo_tributario');
        });
        Schema::dropIfExists('perfis_fiscais');
        Schema::dropIfExists('operacoes_fiscais');
    }
};
