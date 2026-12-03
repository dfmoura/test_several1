<?php

namespace App\Support;

final class Cpf
{
    public static function onlyDigits(string $value): string
    {
        return preg_replace('/\D+/', '', $value) ?? '';
    }

    public static function isValid(string $value): bool
    {
        $cpf = self::onlyDigits($value);
        if (strlen($cpf) !== 11 || preg_match('/^(\d)\1{10}$/', $cpf)) {
            return false;
        }

        for ($t = 9; $t < 11; $t++) {
            $sum = 0;
            for ($i = 0; $i < $t; $i++) {
                $sum += (int) $cpf[$i] * (($t + 1) - $i);
            }
            $dig = ((10 * $sum) % 11) % 10;
            if ((int) $cpf[$t] !== $dig) {
                return false;
            }
        }

        return true;
    }

    public static function format(string $value): string
    {
        $d = self::onlyDigits($value);
        if (strlen($d) !== 11) {
            return $value;
        }

        return sprintf('%s.%s.%s-%s', substr($d, 0, 3), substr($d, 3, 3), substr($d, 6, 3), substr($d, 9, 2));
    }
}
