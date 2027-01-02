<?php

namespace App\Services\Fiscal;

use App\Services\Consulta\FiscalCatalogData;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * IBS/CBS da NF-e de saída no regime regular (CRT 3).
 * Alíquotas legais por data de emissão. IBS/CBS não entram em vNF nem no total a pagar
 * enquanto a cobrança e os títulos não tiverem ADR própria.
 */
final class NfeIbsCbs
{
    public const COBRANCA_INICIO = '2027-03-01';

    /**
     * @return array{
     *   ano: int,
     *   p_uf: string,
     *   p_mun: string,
     *   p_cbs: string,
     *   fonte: string
     * }
     */
    public static function tabela(?Carbon $quando = null): array
    {
        $quando ??= now();
        $ano = (int) $quando->timezone('America/Sao_Paulo')->year;

        if ($ano <= 2026) {
            return [
                'ano' => 2026,
                'p_uf' => '0.1000',
                'p_mun' => '0.0000',
                'p_cbs' => '0.9000',
                'fonte' => 'LC 214/2025 ano-teste 2026',
            ];
        }

        return [
            'ano' => 2027,
            'p_uf' => '0.0500',
            'p_mun' => '0.0500',
            'p_cbs' => '10.4000',
            'fonte' => 'Ato Conjunto RFB/CGIBS nº 29/2026 · Resolução do Senado nº 61/2026',
        ];
    }

    public static function ibsCbsEntraNoTotalAPagar(?Carbon $quando = null): bool
    {
        // Onda 2: destaque de teste. vNF, FAT, boleto e títulos continuam comerciais.
        unset($quando);

        return false;
    }

    /**
     * @return array<string, mixed>
     */
    public static function classificar(?string $cstCbs, ?string $cClassTrib, ?Carbon $quando = null): array
    {
        $quando ??= now();
        $cst = str_pad(substr(preg_replace('/\D/', '', (string) $cstCbs) ?: '', 0, 3), 3, '0', STR_PAD_LEFT);
        $classe = preg_replace('/\D/', '', (string) $cClassTrib) ?: '';

        if (strlen(preg_replace('/\D/', '', (string) $cstCbs) ?: '') !== 3) {
            throw ValidationException::withMessages([
                'cst_cbs' => 'CRT 3 exige CST IBS/CBS confirmado pelo contador.',
            ]);
        }
        if (strlen($classe) !== 6) {
            throw ValidationException::withMessages([
                'cclass_trib' => 'CRT 3 exige cClassTrib confirmado pelo contador.',
            ]);
        }
        if (! str_starts_with($classe, $cst)) {
            throw ValidationException::withMessages([
                'cclass_trib' => 'O cClassTrib deve começar com o CST IBS/CBS.',
            ]);
        }

        $cstRow = FiscalCatalogData::cstCbsPorCodigo($cst);
        if ($cstRow === null) {
            throw ValidationException::withMessages([
                'cst_cbs' => 'CST IBS/CBS fora da tabela oficial.',
            ]);
        }

        $row = FiscalCatalogData::cClassTribPorCodigo($classe);
        if ($row === null) {
            throw ValidationException::withMessages([
                'cclass_trib' => 'cClassTrib fora da tabela oficial.',
            ]);
        }
        if (! (bool) ($row['ind_nfe'] ?? false)) {
            throw ValidationException::withMessages([
                'cclass_trib' => 'Este cClassTrib não vale para NF-e modelo 55.',
            ]);
        }
        if (($row['cst'] ?? '') !== $cst) {
            throw ValidationException::withMessages([
                'cclass_trib' => 'O cClassTrib não pertence ao CST IBS/CBS informado.',
            ]);
        }

        $dia = $quando->timezone('America/Sao_Paulo')->toDateString();
        $ini = (string) ($row['vigencia_ini'] ?? '');
        $fim = $row['vigencia_fim'] ?? null;
        if ($ini !== '' && $dia < $ini) {
            throw ValidationException::withMessages([
                'cclass_trib' => 'cClassTrib ainda não vigente na data da NF-e.',
            ]);
        }
        if (is_string($fim) && $fim !== '' && $dia > $fim) {
            throw ValidationException::withMessages([
                'cclass_trib' => 'cClassTrib fora de vigência na data da NF-e.',
            ]);
        }

        return $row;
    }

    /**
     * @return array{
     *   vbc: string,
     *   vuf: string,
     *   vmun: string,
     *   vibs: string,
     *   vcbs: string,
     *   p_uf: string,
     *   p_mun: string,
     *   p_cbs: string,
     *   p_red_ibs: string,
     *   p_red_cbs: string,
     *   p_efet_uf: string,
     *   p_efet_mun: string,
     *   p_efet_cbs: string,
     *   exige_gred: bool,
     *   cst: string,
     *   cclass_trib: string,
     *   fonte: string
     * }
     */
    public static function calcular(
        string $base,
        mixed $aliquotaCbs = null,
        ?string $cstCbs = null,
        ?string $cClassTrib = null,
        ?Carbon $quando = null,
    ): array {
        $quando ??= now();
        $row = self::classificar($cstCbs, $cClassTrib, $quando);
        $tab = self::tabela($quando);
        $pRedIbs = self::pct4((string) ($row['perc_red_ibs'] ?? '0'));
        $pRedCbs = self::pct4((string) ($row['perc_red_cbs'] ?? '0'));
        $pCbsNominal = self::aliquotaOverride($aliquotaCbs, $tab['p_cbs']);
        $pEfetUf = self::aliquotaEfetiva($tab['p_uf'], $pRedIbs);
        $pEfetMun = self::aliquotaEfetiva($tab['p_mun'], $pRedIbs);
        $pEfetCbs = self::aliquotaEfetiva($pCbsNominal, $pRedCbs);
        $vBc = self::money($base);
        $vUf = self::parcela($vBc, $pEfetUf);
        $vMun = self::parcela($vBc, $pEfetMun);
        $vCbs = self::parcela($vBc, $pEfetCbs);
        $vIbs = self::money(bcadd($vUf, $vMun, 8));

        return [
            'vbc' => $vBc,
            'vuf' => $vUf,
            'vmun' => $vMun,
            'vibs' => $vIbs,
            'vcbs' => $vCbs,
            'p_uf' => $tab['p_uf'],
            'p_mun' => $tab['p_mun'],
            'p_cbs' => $pCbsNominal,
            'p_red_ibs' => $pRedIbs,
            'p_red_cbs' => $pRedCbs,
            'p_efet_uf' => $pEfetUf,
            'p_efet_mun' => $pEfetMun,
            'p_efet_cbs' => $pEfetCbs,
            'exige_gred' => bccomp($pRedIbs, '0', 4) > 0 || bccomp($pRedCbs, '0', 4) > 0,
            'cst' => (string) $row['cst'],
            'cclass_trib' => (string) $row['codigo'],
            'fonte' => $tab['fonte'],
        ];
    }

    /**
     * @param  array<string, mixed>  $calc
     */
    public static function xmlItem(array $calc): string
    {
        $gRedUf = self::xmlGRed($calc, 'p_red_ibs', 'p_efet_uf');
        $gRedMun = self::xmlGRed($calc, 'p_red_ibs', 'p_efet_mun');
        $gRedCbs = self::xmlGRed($calc, 'p_red_cbs', 'p_efet_cbs');

        return '<IBSCBS>'
            .'<CST>'.$calc['cst'].'</CST>'
            .'<cClassTrib>'.$calc['cclass_trib'].'</cClassTrib>'
            .'<gIBSCBS>'
            .'<vBC>'.$calc['vbc'].'</vBC>'
            .'<gIBSUF><pIBSUF>'.$calc['p_uf'].'</pIBSUF>'.$gRedUf.'<vIBSUF>'.$calc['vuf'].'</vIBSUF></gIBSUF>'
            .'<gIBSMun><pIBSMun>'.$calc['p_mun'].'</pIBSMun>'.$gRedMun.'<vIBSMun>'.$calc['vmun'].'</vIBSMun></gIBSMun>'
            .'<vIBS>'.$calc['vibs'].'</vIBS>'
            .'<gCBS><pCBS>'.$calc['p_cbs'].'</pCBS>'.$gRedCbs.'<vCBS>'.$calc['vcbs'].'</vCBS></gCBS>'
            .'</gIBSCBS>'
            .'</IBSCBS>';
    }

    /**
     * @param  array<string, mixed>  $calc
     */
    private static function xmlGRed(array $calc, string $redKey, string $efetKey): string
    {
        if (empty($calc['exige_gred'])) {
            return '';
        }

        return '<gRed><pRedAliq>'.$calc[$redKey].'</pRedAliq><pAliqEfet>'.$calc[$efetKey].'</pAliqEfet></gRed>';
    }

    private static function aliquotaOverride(mixed $valor, string $padrao): string
    {
        $n = preg_replace('/[^\d.]/', '', str_replace(',', '.', (string) $valor)) ?: '';
        if ($n === '' || (float) $n <= 0) {
            return $padrao;
        }

        return number_format((float) $n, 4, '.', '');
    }

    private static function aliquotaEfetiva(string $nominal, string $percRed): string
    {
        $fator = bcsub('1', bcdiv($percRed, '100', 8), 8);

        return number_format((float) bcmul($nominal, $fator, 8), 4, '.', '');
    }

    private static function parcela(string $base, string $percentual): string
    {
        return self::money(bcdiv(bcmul($base, $percentual, 8), '100', 8));
    }

    private static function money(string $n): string
    {
        return number_format((float) $n, 2, '.', '');
    }

    private static function pct4(string $n): string
    {
        return number_format((float) $n, 4, '.', '');
    }
}
