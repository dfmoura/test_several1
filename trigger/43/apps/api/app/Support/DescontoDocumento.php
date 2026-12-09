<?php

namespace App\Support;

use App\Models\Pedido;
use App\Services\Comercial\PrecoTravadoPedido;

/**
 * Desconto do documento (cabeçalho, R$) — ADR_DESCONTO_DOCUMENTO_ORC_PED_FAT.
 * Fora do motor e do preço travado; fecha bruto → líquido no FAT.
 */
final class DescontoDocumento
{
    public static function doPedido(Pedido $pedido): string
    {
        $input = is_array($pedido->snapshot['input'] ?? null) ? $pedido->snapshot['input'] : [];

        return self::normalizar($input['valor_desconto'] ?? 0);
    }

    public static function normalizar(mixed $raw): string
    {
        return PrecoTravadoPedido::fromMixed($raw, PadraoDecimal::SCALE_MONEY) ?? '0.00';
    }

    /**
     * @return array{desconto: string, liquido: string}
     */
    public static function aplicarNoBruto(string $bruto, string $informado): array
    {
        $bruto = PadraoDecimal::roundHalfUp($bruto, PadraoDecimal::SCALE_MONEY);
        $informado = self::normalizar($informado);
        if (bccomp($informado, '0', PadraoDecimal::SCALE_MONEY) < 0) {
            $informado = '0.00';
        }
        $desconto = bccomp($informado, $bruto, PadraoDecimal::SCALE_MONEY) > 0
            ? $bruto
            : $informado;
        $liquido = PadraoDecimal::roundHalfUp(
            bcsub($bruto, $desconto, PadraoDecimal::SCALE_MONEY + 2),
            PadraoDecimal::SCALE_MONEY
        );

        return [
            'desconto' => $desconto,
            'liquido' => $liquido,
        ];
    }

    /**
     * Parcela do desconto atribuível às etiquetas (base de comissão).
     */
    public static function parcelaSobreBase(string $desconto, string $base, string $bruto): string
    {
        $desconto = PadraoDecimal::roundHalfUp($desconto, PadraoDecimal::SCALE_MONEY);
        $base = PadraoDecimal::roundHalfUp($base, PadraoDecimal::SCALE_MONEY);
        $bruto = PadraoDecimal::roundHalfUp($bruto, PadraoDecimal::SCALE_MONEY);
        if (bccomp($desconto, '0', PadraoDecimal::SCALE_MONEY) <= 0
            || bccomp($base, '0', PadraoDecimal::SCALE_MONEY) <= 0
            || bccomp($bruto, '0', PadraoDecimal::SCALE_MONEY) <= 0) {
            return '0.00';
        }

        $share = PadraoDecimal::roundHalfUp(
            bcmul($desconto, bcdiv($base, $bruto, 8), PadraoDecimal::SCALE_MONEY + 4),
            PadraoDecimal::SCALE_MONEY
        );
        if (bccomp($share, $base, PadraoDecimal::SCALE_MONEY) > 0) {
            return $base;
        }

        return $share;
    }
}
