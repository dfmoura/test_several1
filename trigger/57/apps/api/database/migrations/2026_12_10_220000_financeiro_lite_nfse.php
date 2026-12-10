<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Financeiro lite + caixa NFS-e. Aditivo: títulos atuais permanecem a receber do FAT.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('financeiro_naturezas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->string('nome', 80);
            $table->string('grupo', 20); // RECEITA|DESPESA|TRANSFERENCIA
            $table->boolean('ativo')->default(true);
            $table->boolean('sistema')->default(false);
            $table->timestamps();
        });

        $now = now();
        $seed = [
            ['REC-VENDA', 'Receita de venda', 'RECEITA'],
            ['DESP-MERC', 'Compra de mercadoria', 'DESPESA'],
            ['DESP-SERV', 'Serviço tomado', 'DESPESA'],
            ['DESP-FRETE', 'Frete', 'DESPESA'],
            ['DESP-OPER', 'Despesa operacional', 'DESPESA'],
            ['DESP-TARIFA', 'Tarifa bancária', 'DESPESA'],
            ['TRF-CONTAS', 'Transferência entre contas', 'TRANSFERENCIA'],
            ['OUTROS', 'Outros', 'DESPESA'],
        ];
        foreach ($seed as [$codigo, $nome, $grupo]) {
            DB::table('financeiro_naturezas')->insert([
                'codigo' => $codigo,
                'nome' => $nome,
                'grupo' => $grupo,
                'ativo' => true,
                'sistema' => true,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        }

        Schema::table('titulos', function (Blueprint $table) {
            $table->string('tipo', 12)->default('RECEBER')->after('codigo');
            $table->decimal('saldo', 18, 2)->nullable()->after('valor');
            $table->foreignId('natureza_id')->nullable()->after('parceiro_id')->constrained('financeiro_naturezas')->nullOnDelete();
            $table->foreignId('documento_entrada_id')->nullable()->after('faturamento_id')->constrained('documentos_entrada')->nullOnDelete();
            $table->unsignedBigInteger('nfse_tomada_id')->nullable()->after('documento_entrada_id');
            $table->string('descricao', 180)->nullable()->after('origem');
            $table->string('baixa_forma', 20)->nullable()->after('baixa_origem');
            $table->index(['tipo', 'status', 'vencimento']);
        });

        Schema::table('titulos', function (Blueprint $table) {
            $table->dropForeign(['faturamento_id']);
        });
        Schema::table('titulos', function (Blueprint $table) {
            $table->unsignedBigInteger('faturamento_id')->nullable()->change();
            $table->foreign('faturamento_id')->references('id')->on('faturamentos');
        });

        $receitaId = DB::table('financeiro_naturezas')->where('codigo', 'REC-VENDA')->value('id');
        DB::table('titulos')->orderBy('id')->chunkById(200, function ($rows) use ($receitaId) {
            foreach ($rows as $row) {
                DB::table('titulos')->where('id', $row->id)->update([
                    'tipo' => 'RECEBER',
                    'natureza_id' => $receitaId,
                    'saldo' => $row->status === 'ABERTO' ? $row->valor : 0,
                ]);
            }
        });

        Schema::create('nfse_tomadas', function (Blueprint $table) {
            $table->id();
            $table->string('codigo', 24)->unique();
            $table->string('chave', 60)->unique();
            $table->string('numero', 24)->nullable();
            $table->date('emitido_em')->nullable();
            $table->string('prestador_documento', 20)->nullable();
            $table->string('prestador_nome', 160)->nullable();
            $table->decimal('valor_total', 18, 2)->nullable();
            $table->string('status', 16)->default('CAIXA'); // CAIXA|VINCULADA|IGNORADA
            $table->string('xml_path', 255)->nullable();
            $table->foreignId('parceiro_id')->nullable()->constrained('parceiros')->nullOnDelete();
            $table->foreignId('natureza_id')->nullable()->constrained('financeiro_naturezas')->nullOnDelete();
            $table->foreignId('uploaded_by')->nullable()->constrained('users')->nullOnDelete();
            $table->timestamp('vinculado_em')->nullable();
            $table->timestamps();
            $table->index(['status', 'emitido_em']);
        });

        Schema::table('titulos', function (Blueprint $table) {
            $table->foreign('nfse_tomada_id')->references('id')->on('nfse_tomadas')->nullOnDelete();
        });

        Schema::create('financeiro_contas', function (Blueprint $table) {
            $table->id();
            $table->string('nome', 80);
            $table->string('banco', 40)->nullable();
            $table->string('origem', 12)->default('MANUAL'); // INTER|OFX|MANUAL
            $table->string('agencia', 12)->nullable();
            $table->string('numero', 24)->nullable();
            $table->boolean('ativo')->default(true);
            $table->timestamps();
        });

        Schema::create('financeiro_movimentos', function (Blueprint $table) {
            $table->id();
            $table->foreignId('conta_id')->constrained('financeiro_contas')->cascadeOnDelete();
            $table->date('data');
            $table->decimal('valor', 18, 2); // + crédito, − débito
            $table->string('descricao', 180)->nullable();
            $table->string('fitid', 80)->nullable();
            $table->string('origem', 12)->default('MANUAL');
            $table->string('status', 16)->default('PENDENTE'); // PENDENTE|CONCILIADO|IGNORADO
            $table->foreignId('natureza_id')->nullable()->constrained('financeiro_naturezas')->nullOnDelete();
            $table->timestamps();
            $table->unique(['conta_id', 'fitid']);
            $table->index(['conta_id', 'status', 'data']);
        });

        Schema::create('financeiro_conciliacoes', function (Blueprint $table) {
            $table->id();
            $table->foreignId('movimento_id')->constrained('financeiro_movimentos')->cascadeOnDelete();
            $table->foreignId('titulo_id')->constrained('titulos')->cascadeOnDelete();
            $table->decimal('valor', 18, 2);
            $table->timestamps();
            $table->unique(['movimento_id', 'titulo_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('financeiro_conciliacoes');
        Schema::dropIfExists('financeiro_movimentos');
        Schema::dropIfExists('financeiro_contas');
        Schema::table('titulos', function (Blueprint $table) {
            $table->dropForeign(['nfse_tomada_id']);
        });
        Schema::dropIfExists('nfse_tomadas');
        Schema::table('titulos', function (Blueprint $table) {
            $table->dropConstrainedForeignId('natureza_id');
            $table->dropConstrainedForeignId('documento_entrada_id');
            $table->dropColumn(['tipo', 'saldo', 'nfse_tomada_id', 'descricao', 'baixa_forma']);
        });
        Schema::dropIfExists('financeiro_naturezas');
    }
};
