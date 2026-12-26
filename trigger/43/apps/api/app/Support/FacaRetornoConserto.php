<?php

namespace App\Support;

/**
 * Lê o XML soberano da NF-e de retorno e da remessa citada. Não inventa CFOP de emissão.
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
     * @return array{
     *   cfop: string|null,
     *   nat_op: string|null,
     *   x_prod: string|null,
     *   ncm: string|null,
     *   v_nf: string|null,
     *   csosn: string|null,
     *   cst_icms: string|null,
     *   remessa_nf_numero: string|null,
     *   remessa_emitida_em: string|null
     * }
     */
    public static function snapshot(?string $xml): array
    {
        $cfop = self::tag($xml, 'CFOP');
        $nat = self::tag($xml, 'natOp');
        $prod = self::tag($xml, 'xProd');
        $ncm = self::tag($xml, 'NCM');
        $vNf = self::tag($xml, 'vNF');
        $csosn = self::tag($xml, 'CSOSN');
        $cst = null;
        if (is_string($xml) && preg_match('/<ICMS>.*?<CST>\s*(\d{2,3})\s*<\/CST>/s', $xml, $m)) {
            $cst = $m[1];
        }

        $remessa = null;
        $remessaEm = null;
        if (is_string($xml) && $xml !== '') {
            if (preg_match('/NOTA\(S\)\s+FISCAL\(IS\)\s*([0-9.\-\/]+)/i', $xml, $m)
                || preg_match('/NF-?e\s*n[ºo°.]?\s*([0-9.\-\/]+)/i', $xml, $m)
            ) {
                $remessa = trim($m[1], " \t.-");
            }
            if (preg_match('/EMISSAO\(OES\)\s*(\d{2}\/\d{2}\/\d{4})/i', $xml, $m)
                || preg_match('/EMISS[AÃ]O\s*(\d{2}\/\d{2}\/\d{4})/i', $xml, $m)
            ) {
                $dt = \DateTimeImmutable::createFromFormat('d/m/Y', $m[1]);
                $remessaEm = $dt ? $dt->format('Y-m-d') : null;
            }
        }

        return [
            'cfop' => $cfop,
            'nat_op' => $nat,
            'x_prod' => $prod,
            'ncm' => $ncm,
            'v_nf' => $vNf,
            'csosn' => $csosn,
            'cst_icms' => $cst,
            'remessa_nf_numero' => $remessa !== '' ? $remessa : null,
            'remessa_emitida_em' => $remessaEm,
        ];
    }

    /**
     * @return array{c_trib_nac: string|null, x_desc_serv: string|null, v_serv: string|null}
     */
    public static function snapshotNfse(?string $xml): array
    {
        return [
            'c_trib_nac' => self::tag($xml, 'cTribNac'),
            'x_desc_serv' => self::tag($xml, 'xDescServ'),
            'v_serv' => self::tag($xml, 'vServ') ?? self::tag($xml, 'vLiq'),
        ];
    }

    private static function tag(?string $xml, string $tag): ?string
    {
        if (! is_string($xml) || $xml === '') {
            return null;
        }
        if (preg_match('/<'.$tag.'>([^<]+)/', $xml, $m)) {
            $v = trim($m[1]);

            return $v !== '' ? $v : null;
        }

        return null;
    }
}
