<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Setup fiscal da instalação (ADR-028). Sem empresa_id (ADR-001).
 * Seed CRT 1/4 = comportamento atual. CRT 2/3 só rascunho, sem alíquota inventada.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('setups_fiscais', function (Blueprint $table) {
            $table->id();
            $table->string('status', 16);
            $table->date('vigente_de')->nullable();
            $table->date('vigente_ate')->nullable();
            $table->unsignedTinyInteger('crt');
            $table->string('operacao', 20)->default('VENDA_REV');
            $table->string('nat_op', 60);
            $table->char('cfop_interna', 4);
            $table->char('cfop_interestadual', 4);
            $table->char('csosn', 3)->nullable();
            $table->char('cst_icms', 2)->nullable();
            $table->string('icms_modo', 16)->nullable();
            $table->decimal('aliquota_icms_interna', 7, 4)->nullable();
            $table->decimal('aliquota_icms_interestadual', 7, 4)->nullable();
            $table->string('base_legal_icms', 255)->nullable();
            $table->char('cst_pis', 2);
            $table->char('cst_cofins', 2);
            $table->string('pis_cofins_modo', 20)->nullable();
            $table->decimal('aliquota_pis', 7, 4)->nullable();
            $table->decimal('aliquota_cofins', 7, 4)->nullable();
            $table->string('ipi_modo', 20)->default('nao_tributado');
            $table->char('cst_ipi', 2)->nullable();
            $table->char('c_enq', 3)->nullable();
            $table->decimal('aliquota_ipi', 7, 4)->nullable();
            $table->char('cst_cbs', 3)->nullable();
            $table->char('cclass_trib', 6)->nullable();
            $table->decimal('aliquota_cbs', 7, 4)->nullable();
            $table->timestamp('ativado_em')->nullable();
            $table->timestamps();

            $table->index(['status', 'vigente_de']);
        });

        $empresa = DB::table('empresas')->first();
        if (! $empresa || $empresa->crt === null) {
            return;
        }

        $crt = (int) $empresa->crt;
        $agora = now();
        $base = [
            'crt' => $crt,
            'operacao' => 'VENDA_REV',
            'nat_op' => 'Venda de mercadoria adquirida de terceiros',
            'cfop_interna' => '5102',
            'cfop_interestadual' => '6102',
            'ipi_modo' => 'nao_tributado',
            'created_at' => $agora,
            'updated_at' => $agora,
        ];

        if (in_array($crt, [1, 4], true)) {
            DB::table('setups_fiscais')->insert(array_merge($base, [
                'status' => 'ATIVO',
                'vigente_de' => $agora->toDateString(),
                'csosn' => '102',
                'icms_modo' => 'csosn',
                'cst_pis' => '07',
                'cst_cofins' => '07',
                'pis_cofins_modo' => 'simples',
                'ativado_em' => $agora,
            ]));

            return;
        }

        DB::table('setups_fiscais')->insert(array_merge($base, [
            'status' => 'RASCUNHO',
            'csosn' => null,
            'cst_icms' => '00',
            'icms_modo' => 'tributado',
            'cst_pis' => $crt === 2 ? '07' : '01',
            'cst_cofins' => $crt === 2 ? '07' : '01',
            'pis_cofins_modo' => $crt === 2 ? 'simples' : null,
        ]));
    }

    public function down(): void
    {
        Schema::dropIfExists('setups_fiscais');
    }
};
