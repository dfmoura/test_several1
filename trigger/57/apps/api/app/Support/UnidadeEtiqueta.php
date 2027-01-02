<?php

namespace App\Support;

use App\Models\Produto;

/**
 * Unidade do SKU de etiquetas (ADR_015): saldo, venda e item da NF-e em UN.
 * O rolo é volume físico e aparece em infAdProd, nunca como uCom.
 */
final class UnidadeEtiqueta
{
    public const PADRAO = 'UN';

    /** Unidades que o fornecedor usa para faturar por rolo. */
    private const ROLO = ['RL', 'RLO', 'ROL', 'ROLO', 'ROLOS', 'BOB', 'BOBINA', 'BOBINAS'];

    public static function ehRolo(?string $unidade): bool
    {
        $u = strtoupper(preg_replace('/[^A-Za-z]/', '', (string) $unidade) ?? '');

        return in_array($u, self::ROLO, true);
    }

    /** Unidade comercial do item da NF-e de saída (uCom / uTrib / DANFE). */
    public static function daNfe(?Produto $produto): string
    {
        $u = trim((string) ($produto?->unidade_comercial ?? ''));

        return substr($u !== '' ? $u : self::PADRAO, 0, 6);
    }

    public static function fatorNeutro(Produto $produto): bool
    {
        return bccomp((string) ($produto->fator_conversao ?: '1'), '1', 6) === 0;
    }

    /** SKU com unidade de rolo e sem conversão fixa configurada. */
    public static function precisaNormalizar(Produto $produto): bool
    {
        return self::fatorNeutro($produto)
            && (self::ehRolo($produto->unidade_comercial) || self::ehRolo($produto->unidade_interna));
    }
}
