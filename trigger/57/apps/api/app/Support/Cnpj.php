<?php

namespace App\Support;

final class Cnpj
{
    public static function onlyDigits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    public static function format(string $value): string
    {
        $d = self::onlyDigits($value);
        if (strlen($d) !== 14) {
            return $value;
        }

        return sprintf(
            '%s.%s.%s/%s-%s',
            substr($d, 0, 2),
            substr($d, 2, 3),
            substr($d, 5, 3),
            substr($d, 8, 4),
            substr($d, 12, 2),
        );
    }

    public static function isValid(string $value): bool
    {
        $cnpj = self::onlyDigits($value);
        if (strlen($cnpj) !== 14 || preg_match('/^(\d)\1{13}$/', $cnpj)) {
            return false;
        }

        $calc = static function (string $base, array $weights): int {
            $sum = 0;
            foreach ($weights as $i => $w) {
                $sum += (int) $base[$i] * $w;
            }
            $mod = $sum % 11;

            return $mod < 2 ? 0 : 11 - $mod;
        };

        $w1 = [5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $w2 = [6, 5, 4, 3, 2, 9, 8, 7, 6, 5, 4, 3, 2];
        $d1 = $calc(substr($cnpj, 0, 12), $w1);
        $d2 = $calc(substr($cnpj, 0, 12).$d1, $w2);

        return $cnpj[12] == $d1 && $cnpj[13] == $d2;
    }
}
