<?php

namespace App\Support;

/**
 * Telefone BR canônico: só dígitos, DDD + assinante (10 fixo / 11 celular).
 *
 * A Receita/BrasilAPI ainda devolve fixo com 0 de tronco (01938013437).
 * Sem tirar esse 0, a máscara trata 11 dígitos como celular.
 * 0800/0300/0500/0900 permanecem intactos. Estrangeiro longo não é fatiado.
 */
final class TelefoneBr
{
    /** @var array<string, true> */
    private const DDD = [
        '11' => true, '12' => true, '13' => true, '14' => true, '15' => true,
        '16' => true, '17' => true, '18' => true, '19' => true,
        '21' => true, '22' => true, '24' => true, '27' => true, '28' => true,
        '31' => true, '32' => true, '33' => true, '34' => true, '35' => true,
        '37' => true, '38' => true,
        '41' => true, '42' => true, '43' => true, '44' => true, '45' => true,
        '46' => true, '47' => true, '48' => true, '49' => true,
        '51' => true, '53' => true, '54' => true, '55' => true,
        '61' => true, '62' => true, '63' => true, '64' => true, '65' => true,
        '66' => true, '67' => true, '68' => true, '69' => true,
        '71' => true, '73' => true, '74' => true, '75' => true, '77' => true,
        '79' => true,
        '81' => true, '82' => true, '83' => true, '84' => true, '85' => true,
        '86' => true, '87' => true, '88' => true, '89' => true,
        '91' => true, '92' => true, '93' => true, '94' => true, '95' => true,
        '96' => true, '97' => true, '98' => true, '99' => true,
    ];

    public static function canonicalOrNull(mixed $value): ?string
    {
        $canonical = self::canonical($value);

        return $canonical === '' ? null : $canonical;
    }

    public static function canonical(mixed $value): string
    {
        $digits = preg_replace('/\D/', '', (string) ($value ?? '')) ?? '';
        if ($digits === '') {
            return '';
        }

        if ((strlen($digits) === 12 || strlen($digits) === 13) && str_starts_with($digits, '55')) {
            $digits = substr($digits, 2);
        }

        if (self::isServicoNacional($digits)) {
            return $digits;
        }

        if ((strlen($digits) === 11 || strlen($digits) === 12) && str_starts_with($digits, '0')) {
            $ddd = substr($digits, 1, 2);
            if (isset(self::DDD[$ddd])) {
                $digits = substr($digits, 1);
            }
        }

        return $digits;
    }

    public static function isServicoNacional(string $digits): bool
    {
        return (bool) preg_match('/^(0800|0300|0500|0900)/', $digits);
    }
}
