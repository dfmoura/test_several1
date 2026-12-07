<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * ADR_016 + ADR_015: modelo comercial por rolo (n_item), sem explodir SKU.
 * Aditivo — volumes existentes ficam null e são backfillados da confirmação quando houver.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('estoque_volumes', function (Blueprint $table) {
            $table->foreignId('modelo_id')
                ->nullable()
                ->after('produto_id')
                ->constrained('modelos')
                ->nullOnDelete();
            $table->index(['modelo_id', 'status']);
        });

        // Backfill a partir de preview.confirmacao.itens (NF já lançadas).
        $docs = DB::table('documentos_entrada')
            ->whereNotNull('preview')
            ->orderBy('id')
            ->get(['id', 'preview']);

        foreach ($docs as $doc) {
            $raw = $doc->preview;
            if (is_array($raw)) {
                $preview = $raw;
            } elseif (is_string($raw) && $raw !== '') {
                $preview = json_decode($raw, true);
            } else {
                continue;
            }
            if (! is_array($preview)) {
                continue;
            }
            $itens = $preview['confirmacao']['itens'] ?? null;
            if (! is_array($itens)) {
                continue;
            }
            foreach ($itens as $row) {
                $nItem = isset($row['n_item']) ? (int) $row['n_item'] : 0;
                $modeloId = isset($row['modelo_id']) ? (int) $row['modelo_id'] : 0;
                if ($nItem < 1 || $modeloId < 1) {
                    continue;
                }
                if (! DB::table('modelos')->where('id', $modeloId)->exists()) {
                    continue;
                }
                DB::table('estoque_volumes')
                    ->where('documento_entrada_id', $doc->id)
                    ->where('n_item', $nItem)
                    ->whereNull('modelo_id')
                    ->update(['modelo_id' => $modeloId]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('estoque_volumes', function (Blueprint $table) {
            $table->dropConstrainedForeignId('modelo_id');
        });
    }
};
