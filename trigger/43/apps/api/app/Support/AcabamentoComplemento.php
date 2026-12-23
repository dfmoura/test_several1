<?php

namespace App\Support;

/**
 * Complemento do acabamento no ORC.
 * O rótulo aparece no orçamento, pedido e OP. A tarifa é a linha do catálogo que dá o preço.
 * VERNIZ LOCALIZADO segue o VERNIZ em preço, perda e grupo de matéria-prima.
 */
final class AcabamentoComplemento
{
    public const VERNIZ = 'VERNIZ';

    public const VERNIZ_LOCALIZADO = 'VERNIZ LOCALIZADO';

    public const COLA = 'COLA';

    /** @var list<string> */
    public const TODOS = [self::VERNIZ, self::VERNIZ_LOCALIZADO, self::COLA];

    /** Rótulo válido em caixa alta; vazio quando não há complemento. */
    public static function normalizar(mixed $raw): string
    {
        $c = preg_replace('/\s+/u', ' ', mb_strtoupper(trim((string) $raw), 'UTF-8')) ?? '';

        return in_array($c, self::TODOS, true) ? $c : '';
    }

    /** Nome da tarifa no catálogo para este complemento. */
    public static function tarifa(mixed $raw): string
    {
        $c = self::normalizar($raw);

        return $c === self::VERNIZ_LOCALIZADO ? self::VERNIZ : $c;
    }

    /** Só o verniz vai sem filme. Cola acompanha laminação ou cold. */
    public static function dispensaFilme(string $complemento): bool
    {
        return self::tarifa($complemento) === self::VERNIZ;
    }
}
