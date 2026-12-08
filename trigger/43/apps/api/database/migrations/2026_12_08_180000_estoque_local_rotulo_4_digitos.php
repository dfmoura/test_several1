<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Rótulo do local: L######## → L#### (mesmo id / FKs).
 * ADR_CADASTRO_INSUMO_VOLUME — emenda 2026-12-08.
 * Não reutiliza a migration 2026_10_16 (histórica). QR antigo resolve por id + número.
 */
return new class extends Migration
{
    private const PAD = 4;

    private const NUMERO_MAX = 9999;

    public function up(): void
    {
        $rows = DB::table('estoque_enderecos')
            ->orderBy('empresa_id')
            ->orderBy('id')
            ->get(['id', 'empresa_id', 'codigo']);

        foreach ($rows as $row) {
            $codigo = (string) $row->codigo;
            $numero = null;

            if (preg_match('/^L(\d{8})$/', $codigo, $m) === 1
                || preg_match('/^P(\d{8})$/', $codigo, $m) === 1) {
                $numero = (int) $m[1];
            }

            if ($numero === null) {
                continue;
            }

            if ($numero < 1 || $numero > self::NUMERO_MAX) {
                throw new RuntimeException(
                    "estoque_enderecos #{$row->id} codigo={$codigo}: número fora de 1–".self::NUMERO_MAX
                    .' — encurtamento abortado.'
                );
            }

            $novo = 'L'.str_pad((string) $numero, self::PAD, '0', STR_PAD_LEFT);
            if ($novo === $codigo) {
                continue;
            }

            $ocupado = DB::table('estoque_enderecos')
                ->where('empresa_id', $row->empresa_id)
                ->where('codigo', $novo)
                ->where('id', '!=', $row->id)
                ->value('id');

            if ($ocupado !== null) {
                DB::table('estoque_lotes')
                    ->where('endereco_id', $row->id)
                    ->update(['endereco_id' => $ocupado]);

                if (Schema::hasColumn('estoque_saldos', 'endereco_id')) {
                    DB::table('estoque_saldos')
                        ->where('endereco_id', $row->id)
                        ->update(['endereco_id' => $ocupado]);
                }

                if (Schema::hasColumn('estoque_ajustes', 'endereco_id')) {
                    DB::table('estoque_ajustes')
                        ->where('endereco_id', $row->id)
                        ->update(['endereco_id' => $ocupado]);
                }

                if (Schema::hasColumn('estoque_inventario_leituras', 'endereco_id')) {
                    DB::table('estoque_inventario_leituras')
                        ->where('endereco_id', $row->id)
                        ->update(['endereco_id' => $ocupado]);
                }

                DB::table('estoque_enderecos')->where('id', $row->id)->update([
                    'codigo' => 'LEG-'.$row->id,
                    'ativo' => false,
                ]);

                continue;
            }

            DB::table('estoque_enderecos')->where('id', $row->id)->update([
                'codigo' => $novo,
            ]);
        }
    }

    public function down(): void
    {
        $rows = DB::table('estoque_enderecos')->orderBy('id')->get(['id', 'codigo']);
        foreach ($rows as $row) {
            if (preg_match('/^L(\d{4})$/', (string) $row->codigo, $m) !== 1) {
                continue;
            }

            $n = (int) $m[1];
            $antigo = 'L'.str_pad((string) $n, 8, '0', STR_PAD_LEFT);

            $ocupado = DB::table('estoque_enderecos')
                ->where('codigo', $antigo)
                ->where('id', '!=', $row->id)
                ->exists();
            if ($ocupado) {
                continue;
            }

            DB::table('estoque_enderecos')->where('id', $row->id)->update([
                'codigo' => $antigo,
            ]);
        }
    }
};
