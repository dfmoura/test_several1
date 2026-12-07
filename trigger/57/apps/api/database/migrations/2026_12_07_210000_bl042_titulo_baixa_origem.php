<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * BL-042 — liquidação financeira alinhada ao pré-recebimento (ADR-018).
 * Aditiva: baixa_origem + backfill TIT ABERTO de vendas já PAGA → BAIXADO.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('titulos', function (Blueprint $table) {
            $table->string('baixa_origem', 24)->nullable()->after('baixado_em');
        });

        // Dados atuais: se a VEN já estava PAGA, o TIT em aberto é fantasma — liquida sem apagar.
        $ids = DB::table('titulos as t')
            ->join('faturamentos as f', 'f.id', '=', 't.faturamento_id')
            ->join('vendas as v', 'v.id', '=', 'f.venda_id')
            ->where('t.status', 'ABERTO')
            ->where('f.status', 'CONFIRMADO')
            ->where('v.cobranca_status', 'PAGA')
            ->select([
                't.id as titulo_id',
                'v.cobranca_paga_em',
                'f.confirmado_em',
            ])
            ->get();

        $agora = now();
        foreach ($ids as $row) {
            $quando = $row->cobranca_paga_em ?: ($row->confirmado_em ?: $agora);
            DB::table('titulos')->where('id', $row->titulo_id)->update([
                'status' => 'BAIXADO',
                'baixado_em' => $quando,
                'baixa_origem' => 'PRE_RECEBIMENTO',
                'updated_at' => $agora,
            ]);
        }
    }

    public function down(): void
    {
        Schema::table('titulos', function (Blueprint $table) {
            $table->dropColumn('baixa_origem');
        });
    }
};
