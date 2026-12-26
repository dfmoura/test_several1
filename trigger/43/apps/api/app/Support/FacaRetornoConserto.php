<?php

namespace App\Support;

/**
 * Lê o XML soberano da NF-e destinada. Não inventa CFOP de emissão.
 */
final class FacaRetornoConserto
{
    /** @var list<string> */
    public const CFOPS_RETORNO = ['1916', '2916', '5916', '6916'];

    public static function xmlEhRetorno(?string $xml): bool
    {
        if ($xml === null || trim($xml) === '') {
            return false;
        }

        if (preg_match_all('/<CFOP>\s*(\d{4})\s*<\/CFOP>/', $xml, $m)) {
            foreach ($m[1] as $cfop) {
                if (in_array($cfop, self::CFOPS_RETORNO, true)) {
                    return true;
                }
            }
        }

        return (bool) preg_match('/conserto\s*\/\s*reparo/i', $xml);
    }

    /**
     * @return array{cfop: string|null, nat_op: string|null, x_prod: string|null}
     */
    public static function snapshot(?string $xml): array
    {
        $cfop = null;
        $nat = null;
        $prod = null;
        if (is_string($xml) && $xml !== '') {
            if (preg_match('/<CFOP>\s*(\d{4})\s*<\/CFOP>/', $xml, $m)) {
                $cfop = $m[1];
            }
            if (preg_match('/<natOp>([^<]+)/', $xml, $m)) {
                $nat = trim($m[1]);
            }
            if (preg_match('/<xProd>([^<]+)/', $xml, $m)) {
                $prod = trim($m[1]);
            }
        }

        return [
            'cfop' => $cfop,
            'nat_op' => $nat,
            'x_prod' => $prod,
        ];
    }
}
