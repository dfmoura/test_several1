<?php

namespace App\Services\Fiscal;

use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * IBS/CBS do Simples “puro” (CRT 1) na NF-e, NT 2026.005.
 * Obrigatório a partir de 01/03/2027. MEI não entra. Sem alíquota inventada.
 */
final class NfeSimplesIbsCbs
{
    public const INICIO = '2027-03-01';

    /** @var list<string> */
    public const C_ATIV_SN = ['01', '02', '03', '04', '90'];

    public static function obrigatorio(?Carbon $quando = null): bool
    {
        $quando ??= now();

        return $quando->timezone('America/Sao_Paulo')->toDateString() >= self::INICIO;
    }

    /**
     * nenhum | regular | simples_sn
     */
    public static function modoSaida(int $crt, ?Carbon $quando = null): string
    {
        if ($crt === 3) {
            return 'regular';
        }
        if ($crt === 1 && self::obrigatorio($quando)) {
            return 'simples_sn';
        }

        return 'nenhum';
    }

    public static function cAtivSn(?string $codigo): string
    {
        $d = preg_replace('/\D/', '', (string) $codigo) ?: '';
        if ($d === '') {
            throw ValidationException::withMessages([
                'c_ativ_sn' => 'CRT 1 a partir de 01/03/2027 exige o código de atividade do Simples confirmado pelo contador.',
            ]);
        }
        $codigo = str_pad(substr($d, 0, 2), 2, '0', STR_PAD_LEFT);
        if (! in_array($codigo, self::C_ATIV_SN, true)) {
            throw ValidationException::withMessages([
                'c_ativ_sn' => 'Código de atividade do Simples fora da NT 2026.005.',
            ]);
        }

        return $codigo;
    }

    /**
     * @return array{
     *   cst: string,
     *   cclass_trib: string,
     *   c_ativ_sn: string,
     *   vbc: string,
     *   p_ibs_sn: string,
     *   p_cbs_sn: string,
     *   v_ibs_sn: string,
     *   v_cbs_sn: string
     * }
     */
    public static function calcular(
        string $base,
        mixed $aliquotaIbsSn,
        mixed $aliquotaCbsSn,
        ?string $cstCbs,
        ?string $cClassTrib,
        ?string $cAtivSn,
        ?Carbon $quando = null,
    ): array {
        $quando ??= now();
        $row = NfeIbsCbs::classificar($cstCbs, $cClassTrib, $quando);
        $pIbs = self::aliquotaObrigatoria($aliquotaIbsSn, 'alíquota efetiva do IBS do Simples');
        $pCbs = self::aliquotaObrigatoria($aliquotaCbsSn, 'alíquota efetiva da CBS do Simples');
        $vBc = self::money($base);

        return [
            'cst' => (string) $row['cst'],
            'cclass_trib' => (string) $row['codigo'],
            'c_ativ_sn' => self::cAtivSn($cAtivSn),
            'vbc' => $vBc,
            'p_ibs_sn' => $pIbs,
            'p_cbs_sn' => $pCbs,
            'v_ibs_sn' => self::parcela($vBc, $pIbs),
            'v_cbs_sn' => self::parcela($vBc, $pCbs),
        ];
    }

    /**
     * @param  array<string, mixed>  $calc
     */
    public static function xmlItem(array $calc): string
    {
        return '<IBSCBS>'
            .'<CST>'.$calc['cst'].'</CST>'
            .'<cClassTrib>'.$calc['cclass_trib'].'</cClassTrib>'
            .'<gTribSN>'
            .'<gIBSSN><pIBSSN>'.$calc['p_ibs_sn'].'</pIBSSN><vIBSSN>'.$calc['v_ibs_sn'].'</vIBSSN></gIBSSN>'
            .'<gCBSSN><pCBSSN>'.$calc['p_cbs_sn'].'</pCBSSN><vCBSSN>'.$calc['v_cbs_sn'].'</vCBSSN></gCBSSN>'
            .'</gTribSN>'
            .'</IBSCBS>';
    }

    public static function xmlTot(string $vBc, string $vIbs, string $vCbs): string
    {
        return '<IBSCBSTot>'
            .'<vBCIBSCBS>'.$vBc.'</vBCIBSCBS>'
            .'<gTribSN><vIBSSN>'.$vIbs.'</vIBSSN><vCBSSN>'.$vCbs.'</vCBSSN></gTribSN>'
            .'</IBSCBSTot>';
    }

    private static function aliquotaObrigatoria(mixed $valor, string $rotulo): string
    {
        if ($valor === null || $valor === '') {
            throw ValidationException::withMessages([
                'aliquota_sn' => 'CRT 1 a partir de 01/03/2027 exige a '.$rotulo.' confirmada pelo contador.',
            ]);
        }
        if (! is_numeric($valor) || (float) $valor < 0) {
            throw ValidationException::withMessages([
                'aliquota_sn' => 'A '.$rotulo.' está inválida.',
            ]);
        }

        return number_format((float) $valor, 4, '.', '');
    }

    private static function parcela(string $base, string $percentual): string
    {
        return self::money(bcdiv(bcmul($base, $percentual, 8), '100', 8));
    }

    private static function money(string $n): string
    {
        return number_format((float) $n, 2, '.', '');
    }
}
