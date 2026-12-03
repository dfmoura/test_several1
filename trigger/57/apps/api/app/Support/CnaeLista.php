<?php

namespace App\Support;

use Illuminate\Validation\ValidationException;

/**
 * Normaliza listas de CNAE (principal e secundários) no padrão BrasilAPI / Receita.
 */
final class CnaeLista
{
    /**
     * @return list<array{codigo: string, descricao: string|null}>|null
     */
    public static function normalizeSecundarios(mixed $raw): ?array
    {
        if ($raw === null || $raw === '') {
            return null;
        }

        if (! is_array($raw)) {
            throw ValidationException::withMessages([
                'cnaes_secundarios' => ['CNAEs secundários devem ser uma lista.'],
            ]);
        }

        $out = [];
        foreach ($raw as $item) {
            if (! is_array($item)) {
                continue;
            }
            $codigo = self::digits((string) ($item['codigo'] ?? ''));
            if ($codigo === '') {
                continue;
            }
            $desc = isset($item['descricao']) ? trim((string) $item['descricao']) : '';
            $out[] = [
                'codigo' => $codigo,
                'descricao' => $desc === '' ? null : $desc,
            ];
        }

        return $out === [] ? null : $out;
    }

    public static function normalizePrincipal(mixed $raw): ?string
    {
        $digits = self::digits((string) ($raw ?? ''));
        if ($digits === '') {
            return null;
        }

        return str_pad($digits, 7, '0', STR_PAD_LEFT);
    }

    private static function digits(string $value): string
    {
        return preg_replace('/\D/', '', $value) ?? '';
    }
}
