<?php

namespace App\Support\Fiscal;

/**
 * indIEDest derivado da IE (padrão profissional: IE manda).
 * 1 = contribuinte · 2 = isento · 9 = não contribuinte.
 */
final class IeIndDest
{
    public const CONTRIBUINTE = 1;

    public const ISENTO = 2;

    public const NAO_CONTRIBUINTE = 9;

    public static function derive(?string $ie): int
    {
        $raw = strtoupper(trim((string) $ie));
        if ($raw === '') {
            return self::NAO_CONTRIBUINTE;
        }

        $norm = preg_replace('/\s+/', ' ', $raw) ?? $raw;
        if (in_array($norm, ['ISENTO', 'ISENTA', 'IE ISENTO', 'IE ISENTA'], true)) {
            return self::ISENTO;
        }

        if (preg_match('/\d/', $norm) === 1) {
            return self::CONTRIBUINTE;
        }

        return self::NAO_CONTRIBUINTE;
    }

    public static function isIeIsento(?string $ie): bool
    {
        return self::derive($ie) === self::ISENTO;
    }

    public static function isIeNumerica(?string $ie): bool
    {
        return self::derive($ie) === self::CONTRIBUINTE;
    }
}
