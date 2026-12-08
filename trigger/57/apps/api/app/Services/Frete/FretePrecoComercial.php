<?php

namespace App\Services\Frete;

/**
 * Preço comercial da cotação SuperFrete (ADR-017).
 * Default OFF: devolve o preço da API sem alteração.
 * Ativo: ceil(preço_API) + acréscimo (padrão R$ 10) — só cotação/snapshot/NF,
 * nunca o valor cobrado pela SuperFrete na etiqueta.
 */
final class FretePrecoComercial
{
    public static function ativo(): bool
    {
        return (bool) config('literp.frete.preco_comercial.ativo', false);
    }

    public static function acrescimo(): float
    {
        return max(0.0, (float) config('literp.frete.preco_comercial.acrescimo', 10));
    }

    /**
     * @return numeric-string preço com 2 casas (ponto)
     */
    public static function aplicar(float|string $precoApi): string
    {
        $n = (float) $precoApi;
        if (! is_finite($n) || $n < 0) {
            $n = 0.0;
        }

        if (! self::ativo()) {
            return number_format($n, 2, '.', '');
        }

        $ajustado = (float) ceil($n) + self::acrescimo();

        return number_format($ajustado, 2, '.', '');
    }
}
