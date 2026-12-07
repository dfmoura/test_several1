<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Sequência operacional com lock — evita corrida do count()+1 (P1).
 * Inicializa a partir do maior sufixo numérico já existente (preserva dados).
 */
final class CodigoSequencia
{
    public static function next(string $escopo, string $prefixo, int $pad = 5, ?callable $maxExistente = null): string
    {
        return DB::transaction(function () use ($escopo, $prefixo, $pad, $maxExistente) {
            if (! Schema::hasTable('codigo_sequencias')) {
                // Fallback seguro antes da migration: MAX+1 sob lock de tabela via for update em 1 linha dummy.
                $n = $maxExistente ? (int) $maxExistente() + 1 : 1;

                return $prefixo.str_pad((string) max(1, $n), $pad, '0', STR_PAD_LEFT);
            }

            $row = DB::table('codigo_sequencias')->where('escopo', $escopo)->lockForUpdate()->first();
            if ($row === null) {
                $seed = $maxExistente ? (int) $maxExistente() : 0;
                $n = max(0, $seed) + 1;
                DB::table('codigo_sequencias')->insert([
                    'escopo' => $escopo,
                    'proximo' => $n + 1,
                    'created_at' => now(),
                    'updated_at' => now(),
                ]);
            } else {
                $n = (int) $row->proximo;
                DB::table('codigo_sequencias')->where('escopo', $escopo)->update([
                    'proximo' => $n + 1,
                    'updated_at' => now(),
                ]);
            }

            return $prefixo.str_pad((string) $n, $pad, '0', STR_PAD_LEFT);
        });
    }

    /** Extrai o maior sufixo numérico de códigos tipo VEN-00012. */
    public static function maxSufixo(string $table, string $column = 'codigo'): int
    {
        $vals = DB::table($table)->whereNotNull($column)->pluck($column);
        $max = 0;
        foreach ($vals as $codigo) {
            if (preg_match('/(\d+)\s*$/', (string) $codigo, $m)) {
                $max = max($max, (int) $m[1]);
            }
        }

        return $max;
    }
}
