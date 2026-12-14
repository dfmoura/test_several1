<?php

namespace App\Services\Financeiro;

/**
 * QR Code em SVG para a consulta pública da NFS-e no DANFSe.
 */
final class NfseDanfseQr
{
    /** @var array<int, array{0: int, 1: int, 2: int, 3: int, 4: int}> */
    private const ECC_M = [
        1 => [10, 1, 16, 0, 0],
        2 => [16, 1, 28, 0, 0],
        3 => [26, 1, 44, 0, 0],
        4 => [18, 2, 32, 0, 0],
        5 => [24, 2, 43, 0, 0],
        6 => [16, 4, 27, 0, 0],
        7 => [18, 4, 31, 0, 0],
        8 => [22, 2, 38, 2, 39],
        9 => [22, 3, 36, 2, 37],
        10 => [26, 4, 43, 1, 44],
    ];

    /** @var array<int, list<int>> */
    private const ALIGN = [
        1 => [],
        2 => [6, 18],
        3 => [6, 22],
        4 => [6, 26],
        5 => [6, 30],
        6 => [6, 34],
        7 => [6, 22, 38],
        8 => [6, 24, 42],
        9 => [6, 26, 46],
        10 => [6, 28, 50],
    ];

    public static function svg(string $texto, int $tamanho = 92): string
    {
        $matriz = self::matriz($texto);
        if ($matriz === []) {
            return '';
        }
        $n = count($matriz);
        $quiet = 2;
        $dim = $n + $quiet * 2;
        $rects = '';
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($matriz[$y][$x]) {
                    $rects .= '<rect x="'.($x + $quiet).'" y="'.($y + $quiet).'" width="1" height="1"/>';
                }
            }
        }

        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 '.$dim.' '.$dim.'" width="'.$tamanho.'" height="'.$tamanho.'" shape-rendering="crispEdges" role="img" aria-label="QR Code da consulta pública da NFS-e"><rect width="'.$dim.'" height="'.$dim.'" fill="#fff"/><g fill="#000">'.$rects.'</g></svg>';
    }

    /** @return list<list<int>> */
    private static function matriz(string $texto): array
    {
        $bytes = array_values(unpack('C*', $texto) ?: []);
        $versao = 0;
        foreach (self::ECC_M as $v => $spec) {
            $capacidade = $spec[1] * $spec[2] + $spec[3] * $spec[4];
            $cabecalho = $v >= 10 ? 20 : 12;
            if (count($bytes) + (int) ceil($cabecalho / 8) <= $capacidade) {
                $versao = $v;
                break;
            }
        }
        if ($versao === 0) {
            return [];
        }

        $bits = self::dados($bytes, $versao);
        $codewords = self::comEcc($bits, $versao);
        $tamanho = 21 + ($versao - 1) * 4;
        $modulos = array_fill(0, $tamanho, array_fill(0, $tamanho, null));
        $reservado = array_fill(0, $tamanho, array_fill(0, $tamanho, false));
        self::padroes($modulos, $reservado, $versao);
        self::reservarFormato($reservado, $tamanho);
        self::colocarDados($modulos, $reservado, $codewords, $versao);

        $melhor = null;
        $melhorNota = PHP_INT_MAX;
        for ($mascara = 0; $mascara < 8; $mascara++) {
            $candidato = $modulos;
            self::aplicarMascara($candidato, $reservado, $mascara);
            self::formato($candidato, $mascara, $tamanho);
            $nota = self::penalidade($candidato);
            if ($nota < $melhorNota) {
                $melhorNota = $nota;
                $melhor = $candidato;
            }
        }

        return array_map(fn (array $linha) => array_map(fn ($v) => $v ? 1 : 0, $linha), $melhor ?? []);
    }

    /** @param list<int> $bytes */
    private static function dados(array $bytes, int $versao): string
    {
        $spec = self::ECC_M[$versao];
        $capacidade = ($spec[1] * $spec[2] + $spec[3] * $spec[4]) * 8;
        $bits = '0100';
        $bits .= str_pad(decbin(count($bytes)), $versao >= 10 ? 16 : 8, '0', STR_PAD_LEFT);
        foreach ($bytes as $b) {
            $bits .= str_pad(decbin($b), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', min(4, $capacidade - strlen($bits)));
        while (strlen($bits) % 8 !== 0) {
            $bits .= '0';
        }
        $pads = ['11101100', '00010001'];
        $i = 0;
        while (strlen($bits) < $capacidade) {
            $bits .= $pads[$i % 2];
            $i++;
        }

        return substr($bits, 0, $capacidade);
    }

    /** @return list<int> */
    private static function comEcc(string $bits, int $versao): array
    {
        [$ecLen, $g1, $d1, $g2, $d2] = self::ECC_M[$versao];
        $dados = [];
        for ($i = 0; $i < strlen($bits); $i += 8) {
            $dados[] = bindec(substr($bits, $i, 8));
        }
        $blocos = [];
        $offset = 0;
        for ($i = 0; $i < $g1; $i++) {
            $blocos[] = array_slice($dados, $offset, $d1);
            $offset += $d1;
        }
        for ($i = 0; $i < $g2; $i++) {
            $blocos[] = array_slice($dados, $offset, $d2);
            $offset += $d2;
        }
        $eccs = [];
        foreach ($blocos as $bloco) {
            $eccs[] = self::reedSolomon($bloco, $ecLen);
        }
        $saida = [];
        $maxData = max($d1, $d2 ?: $d1);
        for ($i = 0; $i < $maxData; $i++) {
            foreach ($blocos as $bloco) {
                if (isset($bloco[$i])) {
                    $saida[] = $bloco[$i];
                }
            }
        }
        for ($i = 0; $i < $ecLen; $i++) {
            foreach ($eccs as $ecc) {
                $saida[] = $ecc[$i];
            }
        }

        return $saida;
    }

    /**
     * @param  list<int>  $dados
     * @return list<int>
     */
    private static function reedSolomon(array $dados, int $grau): array
    {
        $gen = [1];
        for ($i = 0; $i < $grau; $i++) {
            $gen = self::polyMul($gen, [1, self::exp($i)]);
        }
        $res = array_merge($dados, array_fill(0, $grau, 0));
        for ($i = 0, $total = count($dados); $i < $total; $i++) {
            $coef = $res[$i];
            if ($coef === 0) {
                continue;
            }
            for ($j = 0; $j < count($gen); $j++) {
                $res[$i + $j] ^= self::mul($gen[$j], $coef);
            }
        }

        return array_slice($res, count($dados));
    }

    /**
     * @param  list<int>  $a
     * @param  list<int>  $b
     * @return list<int>
     */
    private static function polyMul(array $a, array $b): array
    {
        $out = array_fill(0, count($a) + count($b) - 1, 0);
        foreach ($a as $i => $av) {
            foreach ($b as $j => $bv) {
                $out[$i + $j] ^= self::mul($av, $bv);
            }
        }

        return $out;
    }

    private static function mul(int $a, int $b): int
    {
        if ($a === 0 || $b === 0) {
            return 0;
        }

        return self::exp((self::log($a) + self::log($b)) % 255);
    }

    private static function exp(int $n): int
    {
        static $exp = null;
        if ($exp === null) {
            $exp = array_fill(0, 256, 0);
            $x = 1;
            for ($i = 0; $i < 255; $i++) {
                $exp[$i] = $x;
                $x <<= 1;
                if ($x & 0x100) {
                    $x ^= 0x11d;
                }
            }
        }

        return $exp[$n % 255];
    }

    private static function log(int $n): int
    {
        static $log = null;
        if ($log === null) {
            $log = array_fill(0, 256, 0);
            for ($i = 0; $i < 255; $i++) {
                $log[self::exp($i)] = $i;
            }
        }

        return $log[$n];
    }

    /**
     * @param  list<list<int|null>>  $m
     * @param  list<list<bool>>  $reservado
     */
    private static function padroes(array &$m, array &$reservado, int $versao): void
    {
        $n = count($m);
        self::finder($m, $reservado, 0, 0);
        self::finder($m, $reservado, $n - 7, 0);
        self::finder($m, $reservado, 0, $n - 7);
        for ($i = 8; $i < $n - 8; $i++) {
            self::marcar($m, $reservado, $i, 6, $i % 2 === 0 ? 1 : 0);
            self::marcar($m, $reservado, 6, $i, $i % 2 === 0 ? 1 : 0);
        }
        $pos = self::ALIGN[$versao];
        foreach ($pos as $y) {
            foreach ($pos as $x) {
                if (($x === 6 && $y === 6) || ($x === 6 && $y === $n - 7) || ($x === $n - 7 && $y === 6)) {
                    continue;
                }
                self::alinhamento($m, $reservado, $x, $y);
            }
        }
        self::marcar($m, $reservado, 8, $n - 8, 1);
        if ($versao >= 7) {
            self::versaoBits($m, $reservado, $versao);
        }
    }

    /**
     * @param  list<list<int|null>>  $m
     * @param  list<list<bool>>  $reservado
     */
    private static function finder(array &$m, array &$reservado, int $x0, int $y0): void
    {
        for ($y = -1; $y <= 7; $y++) {
            for ($x = -1; $x <= 7; $x++) {
                $xx = $x0 + $x;
                $yy = $y0 + $y;
                if ($xx < 0 || $yy < 0 || $xx >= count($m) || $yy >= count($m)) {
                    continue;
                }
                $escuro = $x >= 0 && $x <= 6 && $y >= 0 && $y <= 6
                    && ($x === 0 || $x === 6 || $y === 0 || $y === 6 || ($x >= 2 && $x <= 4 && $y >= 2 && $y <= 4));
                self::marcar($m, $reservado, $xx, $yy, $escuro ? 1 : 0);
            }
        }
    }

    /**
     * @param  list<list<int|null>>  $m
     * @param  list<list<bool>>  $reservado
     */
    private static function alinhamento(array &$m, array &$reservado, int $cx, int $cy): void
    {
        for ($y = -2; $y <= 2; $y++) {
            for ($x = -2; $x <= 2; $x++) {
                $escuro = max(abs($x), abs($y)) !== 1;
                self::marcar($m, $reservado, $cx + $x, $cy + $y, $escuro ? 1 : 0);
            }
        }
    }

    /**
     * @param  list<list<int|null>>  $m
     * @param  list<list<bool>>  $reservado
     */
    private static function versaoBits(array &$m, array &$reservado, int $versao): void
    {
        $resto = $versao << 12;
        for ($i = 17; $i >= 12; $i--) {
            if (($resto >> $i) & 1) {
                $resto ^= 0x1F25 << ($i - 12);
            }
        }
        $bits = ($versao << 12) | $resto;
        $n = count($m);
        for ($i = 0; $i < 18; $i++) {
            $bit = ($bits >> $i) & 1;
            $a = $n - 11 + ($i % 3);
            $b = intdiv($i, 3);
            self::marcar($m, $reservado, $a, $b, $bit);
            self::marcar($m, $reservado, $b, $a, $bit);
        }
    }

    /**
     * @param  list<list<bool>>  $reservado
     */
    private static function reservarFormato(array &$reservado, int $n): void
    {
        for ($i = 0; $i < 9; $i++) {
            $reservado[8][$i] = true;
            $reservado[$i][8] = true;
        }
        for ($i = 0; $i < 8; $i++) {
            $reservado[8][$n - 1 - $i] = true;
            $reservado[$n - 1 - $i][8] = true;
        }
    }

    /**
     * @param  list<list<int|null>>  $m
     * @param  list<list<bool>>  $reservado
     */
    private static function marcar(array &$m, array &$reservado, int $x, int $y, int $valor): void
    {
        $m[$y][$x] = $valor;
        $reservado[$y][$x] = true;
    }

    /**
     * @param  list<list<int|null>>  $m
     * @param  list<list<bool>>  $reservado
     * @param  list<int>  $codewords
     */
    private static function colocarDados(array &$m, array $reservado, array $codewords, int $versao): void
    {
        $bits = '';
        foreach ($codewords as $cw) {
            $bits .= str_pad(decbin($cw), 8, '0', STR_PAD_LEFT);
        }
        $bits .= str_repeat('0', $versao >= 2 && $versao <= 6 ? 7 : 0);
        $n = count($m);
        $i = 0;
        $cima = true;
        for ($x = $n - 1; $x > 0; $x -= 2) {
            if ($x === 6) {
                $x--;
            }
            for ($k = 0; $k < $n; $k++) {
                $y = $cima ? $n - 1 - $k : $k;
                foreach ([0, 1] as $dx) {
                    $xx = $x - $dx;
                    if ($reservado[$y][$xx]) {
                        continue;
                    }
                    $m[$y][$xx] = ($i < strlen($bits) && $bits[$i] === '1') ? 1 : 0;
                    $i++;
                }
            }
            $cima = ! $cima;
        }
    }

    /**
     * @param  list<list<int|null>>  $m
     * @param  list<list<bool>>  $reservado
     */
    private static function aplicarMascara(array &$m, array $reservado, int $mascara): void
    {
        $n = count($m);
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($reservado[$y][$x]) {
                    continue;
                }
                $inverte = match ($mascara) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($y, 2) + intdiv($x, 3)) % 2 === 0,
                    5 => (($x * $y) % 2) + (($x * $y) % 3) === 0,
                    6 => ((($x * $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                    default => ((($x + $y) % 2) + (($x * $y) % 3)) % 2 === 0,
                };
                if ($inverte) {
                    $m[$y][$x] = $m[$y][$x] ? 0 : 1;
                }
            }
        }
    }

    /**
     * @param  list<list<int|null>>  $m
     */
    private static function formato(array &$m, int $mascara, int $n): void
    {
        $dados = (0b00 << 3) | $mascara; // ECC M = 00
        $resto = $dados << 10;
        for ($i = 14; $i >= 10; $i--) {
            if (($resto >> $i) & 1) {
                $resto ^= 0x537 << ($i - 10);
            }
        }
        $bits = (($dados << 10) | $resto) ^ 0x5412;
        $seq = [];
        for ($i = 14; $i >= 0; $i--) {
            $seq[] = ($bits >> $i) & 1;
        }
        $coords1 = [[8, 0], [8, 1], [8, 2], [8, 3], [8, 4], [8, 5], [8, 7], [8, 8], [7, 8], [5, 8], [4, 8], [3, 8], [2, 8], [1, 8], [0, 8]];
        foreach ($coords1 as $i => [$y, $x]) {
            $m[$y][$x] = $seq[$i];
        }
        $coords2 = [[$n - 1, 8], [$n - 2, 8], [$n - 3, 8], [$n - 4, 8], [$n - 5, 8], [$n - 6, 8], [$n - 7, 8], [8, $n - 8], [8, $n - 7], [8, $n - 6], [8, $n - 5], [8, $n - 4], [8, $n - 3], [8, $n - 2], [8, $n - 1]];
        foreach ($coords2 as $i => [$y, $x]) {
            $m[$y][$x] = $seq[$i];
        }
        $m[$n - 8][8] = 1;
    }

    /**
     * @param  list<list<int|null>>  $m
     */
    private static function penalidade(array $m): int
    {
        $n = count($m);
        $nota = 0;
        for ($y = 0; $y < $n; $y++) {
            $run = 1;
            for ($x = 1; $x < $n; $x++) {
                if ((bool) $m[$y][$x] === (bool) $m[$y][$x - 1]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $nota += 3 + ($run - 5);
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $nota += 3 + ($run - 5);
            }
        }
        for ($x = 0; $x < $n; $x++) {
            $run = 1;
            for ($y = 1; $y < $n; $y++) {
                if ((bool) $m[$y][$x] === (bool) $m[$y - 1][$x]) {
                    $run++;
                } else {
                    if ($run >= 5) {
                        $nota += 3 + ($run - 5);
                    }
                    $run = 1;
                }
            }
            if ($run >= 5) {
                $nota += 3 + ($run - 5);
            }
        }
        for ($y = 0; $y < $n - 1; $y++) {
            for ($x = 0; $x < $n - 1; $x++) {
                $v = (bool) $m[$y][$x];
                if ($v === (bool) $m[$y][$x + 1] && $v === (bool) $m[$y + 1][$x] && $v === (bool) $m[$y + 1][$x + 1]) {
                    $nota += 3;
                }
            }
        }
        $escuros = 0;
        for ($y = 0; $y < $n; $y++) {
            for ($x = 0; $x < $n; $x++) {
                if ($m[$y][$x]) {
                    $escuros++;
                }
            }
        }
        $pct = (int) (($escuros * 100) / ($n * $n));
        $nota += intdiv(abs($pct - 50), 5) * 10;

        return $nota;
    }
}
