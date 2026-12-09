<?php

namespace App\Services\Financeiro;

use App\Support\PadraoDecimal;

/**
 * Interpreta a condição travada no PED/ORC em parcelas (estudo 32 FATURAMENTO §4).
 * Sem catálogo COND- — texto canônico do snapshot.
 *
 * @phpstan-type ParcelaSpec array{parcela: int, dias: int, peso: string, rotulo: string, sinal: bool}
 * @phpstan-type Avaliacao array{
 *   vazia: bool,
 *   reconhecida: bool,
 *   parcelas: list<ParcelaSpec>,
 *   problemas: list<string>,
 *   percentual_sinal: string|null
 * }
 */
final class CondicaoPagamentoParser
{
    /**
     * Avalia se o texto é apto ao financeiro (gate ORC / aviso FAT / prévia UX).
     *
     * @return Avaliacao
     */
    public function avaliar(?string $condicao): array
    {
        $c = trim((string) $condicao);
        if ($c === '') {
            return [
                'vazia' => true,
                'reconhecida' => false,
                'parcelas' => [$this->spec(1, 28, '1', '28 DDL (padrão)', false)],
                'problemas' => [
                    'Informe a condição de pagamento da proposta (ex.: 28 DDL).',
                ],
                'percentual_sinal' => null,
            ];
        }

        $problemas = $this->problemasPercentuais($c);
        $parcelas = $this->parse($c);
        $naoReconhecida = $this->isFallbackNaoReconhecida($parcelas);

        if ($naoReconhecida) {
            $problemas[] = 'Condição não reconhecida pelo financeiro. Use: À vista, PIX antecipado, N DDL, N dias, 14/28/42 ou 50% sinal + 50% 28 DDL.';
        }

        foreach ($this->problemasPrazoOmitido($parcelas) as $p) {
            $problemas[] = $p;
        }

        $problemas = array_values(array_unique($problemas));

        return [
            'vazia' => false,
            'reconhecida' => ! $naoReconhecida && $problemas === [],
            'parcelas' => $parcelas,
            'problemas' => $problemas,
            'percentual_sinal' => $this->percentualSinalDasParcelas($parcelas),
        ];
    }

    /**
     * Prévia estável para UX/API (sem valor monetário).
     *
     * @return array{
     *   texto: string,
     *   reconhecida: bool,
     *   vazia: bool,
     *   problemas: list<string>,
     *   percentual_sinal: string|null,
     *   parcelas: list<array{parcela: int, dias: int, peso_pct: string, rotulo: string, sinal: bool}>
     * }
     */
    public function preview(?string $condicao): array
    {
        $texto = trim((string) $condicao);
        $aval = $this->avaliar($texto !== '' ? $texto : null);
        $parcelas = [];
        foreach ($aval['parcelas'] as $p) {
            $parcelas[] = [
                'parcela' => (int) $p['parcela'],
                'dias' => (int) $p['dias'],
                'peso_pct' => $this->pesoParaPct($p['peso']),
                'rotulo' => (string) $p['rotulo'],
                'sinal' => (bool) $p['sinal'],
            ];
        }

        return [
            'texto' => $texto,
            'reconhecida' => $aval['reconhecida'],
            'vazia' => $aval['vazia'],
            'problemas' => $aval['problemas'],
            'percentual_sinal' => $aval['percentual_sinal'],
            'parcelas' => $parcelas,
        ];
    }

    /**
     * Percentual de sinal declarado no texto (null se a condição não menciona sinal).
     */
    public function percentualSinal(?string $condicao): ?string
    {
        return $this->percentualSinalDasParcelas($this->parse($condicao));
    }

    /**
     * @return list<ParcelaSpec>
     */
    public function parse(?string $condicao): array
    {
        $c = trim((string) $condicao);
        if ($c === '') {
            return [$this->spec(1, 28, '1', '28 DDL (padrão)', false)];
        }

        $percentuais = $this->parsePercentuais($c);
        if ($percentuais !== []) {
            return $percentuais;
        }

        // "30/60/90" e "30/60/90 dias" / "14/28/42 DDL"
        $semSufixo = preg_replace('/\s*(DDL|dias?)\s*$/i', '', $c) ?? $c;
        if (preg_match('/^\s*\d+(?:\s*\/\s*\d+)+\s*$/', $semSufixo) === 1) {
            $dias = array_map(static fn (string $p): int => (int) trim($p), preg_split('/\s*\/\s*/', trim($semSufixo)) ?: []);
            $n = count($dias);
            $peso = bcdiv('1', (string) max($n, 1), 8);
            $out = [];
            foreach ($dias as $i => $d) {
                $out[] = $this->spec($i + 1, $d, $peso, $d.' DDL', false);
            }

            return $out;
        }

        $fold = $this->fold($c);
        if (preg_match('/\ba\s*vista\b|\bavista\b/', $fold) === 1) {
            return [$this->spec(1, 0, '1', 'À vista', false)];
        }

        // Sugestão canônica da EMP: "PIX antecipado" = pagamento na fatura, 0 dias.
        if (preg_match('/\bantecipad/', $fold) === 1) {
            return [$this->spec(1, 0, '1', 'À vista (antecipado)', false)];
        }

        if (preg_match('/(\d+)\s*ddl/i', $c, $m) === 1) {
            $d = (int) $m[1];

            return [$this->spec(1, $d, '1', $d.' DDL', false)];
        }

        if (preg_match('/(\d+)\s*dias?\b/i', $c, $m) === 1) {
            $d = (int) $m[1];

            return [$this->spec(1, $d, '1', $d.' DDL', false)];
        }

        return [$this->spec(1, 28, '1', '28 DDL (condição não reconhecida)', false)];
    }

    /**
     * Se o sinal já foi apropriado, remove parcelas de sinal e renormaliza o peso do restante.
     *
     * @param  list<ParcelaSpec>  $parcelas
     * @return list<ParcelaSpec>
     */
    public function aposAdiantamento(array $parcelas, bool $adiantamentoApropriado): array
    {
        if (! $adiantamentoApropriado) {
            return $parcelas;
        }

        $rest = array_values(array_filter($parcelas, static fn (array $p): bool => ! $p['sinal']));
        if ($rest === []) {
            return [];
        }

        $soma = '0';
        foreach ($rest as $p) {
            $soma = bcadd($soma, $p['peso'], 8);
        }
        if (bccomp($soma, '0', 8) <= 0) {
            return [];
        }

        $out = [];
        foreach ($rest as $i => $p) {
            $p['peso'] = bcdiv($p['peso'], $soma, 8);
            $p['parcela'] = $i + 1;
            $out[] = $p;
        }

        return $out;
    }

    /**
     * @param  list<ParcelaSpec>  $parcelas
     * @return list<array{parcela: int, dias: int, valor: string, vencimento: string, rotulo: string, sinal: bool}>
     */
    public function ratear(string $valor, array $parcelas, \DateTimeInterface $base): array
    {
        if ($parcelas === [] || bccomp($valor, '0', PadraoDecimal::SCALE_MONEY) <= 0) {
            return [];
        }

        $n = count($parcelas);
        $alocado = '0.00';
        $out = [];
        $diaBase = $base->format('Y-m-d');

        foreach ($parcelas as $i => $p) {
            $ultimo = $i === $n - 1;
            $v = $ultimo
                ? PadraoDecimal::roundHalfUp(bcsub($valor, $alocado, PadraoDecimal::SCALE_MONEY + 2), PadraoDecimal::SCALE_MONEY)
                : PadraoDecimal::roundHalfUp(bcmul($valor, $p['peso'], 8), PadraoDecimal::SCALE_MONEY);
            $alocado = bcadd($alocado, $v, PadraoDecimal::SCALE_MONEY);
            $venc = (new \DateTimeImmutable($diaBase))->modify('+'.((int) $p['dias']).' days')->format('Y-m-d');
            $out[] = [
                'parcela' => $i + 1,
                'dias' => (int) $p['dias'],
                'valor' => $v,
                'vencimento' => $venc,
                'rotulo' => $p['rotulo'],
                'sinal' => (bool) $p['sinal'],
            ];
        }

        return $out;
    }

    /**
     * @param  list<ParcelaSpec>  $parcelas
     */
    private function isFallbackNaoReconhecida(array $parcelas): bool
    {
        return count($parcelas) === 1
            && str_contains((string) ($parcelas[0]['rotulo'] ?? ''), 'não reconhecida');
    }

    /**
     * Parcela % sem prazo e sem ser sinal/à vista → omissão silenciosa (antes virava dia 0).
     *
     * @param  list<ParcelaSpec>  $parcelas
     * @return list<string>
     */
    private function problemasPrazoOmitido(array $parcelas): array
    {
        $out = [];
        foreach ($parcelas as $p) {
            if ($p['sinal']) {
                continue;
            }
            if ((int) $p['dias'] !== 0) {
                continue;
            }
            $fold = $this->fold((string) $p['rotulo']);
            if (preg_match('/a\s*vista|avista|antecipad/', $fold) === 1) {
                continue;
            }
            // Peso < 1 sugere condição percentual com prazo omitido.
            if (bccomp((string) $p['peso'], '1', 8) < 0) {
                $out[] = 'Informe o prazo de cada parcela (ex.: 50% sinal + 50% 28 DDL ou 50% 30 dias).';
                break;
            }
        }

        return $out;
    }

    /**
     * @return list<string>
     */
    private function problemasPercentuais(string $condicao): array
    {
        if (preg_match('/%/', $condicao) !== 1) {
            return [];
        }

        $parts = preg_split('/\s*\+\s*|\s+e\s+/iu', $condicao) ?: [];
        $problemas = [];
        $soma = '0';
        $comPct = 0;

        foreach ($parts as $part) {
            $part = trim($part);
            if ($part === '') {
                continue;
            }
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $part, $m) === 1) {
                $comPct++;
                $soma = bcadd($soma, str_replace(',', '.', $m[1]), 4);
            } else {
                $problemas[] = 'Cada parte da condição percentual precisa ter um % (ex.: 50% sinal + 50% 28 DDL).';

                break;
            }
        }

        if ($comPct >= 1 && $problemas === []) {
            $diff = abs((float) $soma - 100.0);
            if ($diff > 0.05) {
                $problemas[] = 'A soma dos percentuais da condição deve ser 100% (hoje: '.$this->formatPct($soma).'%).';
            }
        }

        return $problemas;
    }

    private function formatPct(string $soma): string
    {
        $trimmed = rtrim(rtrim($soma, '0'), '.');

        return $trimmed !== '' ? $trimmed : '0';
    }

    private function pesoParaPct(string $peso): string
    {
        return $this->formatPct(PadraoDecimal::roundHalfUp(bcmul($peso, '100', 8), 2));
    }

    /**
     * @param  list<ParcelaSpec>  $parcelas
     */
    private function percentualSinalDasParcelas(array $parcelas): ?string
    {
        foreach ($parcelas as $p) {
            if (! $p['sinal']) {
                continue;
            }

            return $this->pesoParaPct((string) $p['peso']);
        }

        return null;
    }

    /**
     * @return list<ParcelaSpec>
     */
    private function parsePercentuais(string $condicao): array
    {
        $parts = preg_split('/\s*\+\s*|\s+e\s+/iu', $condicao) ?: [];
        if (count($parts) < 2 && preg_match('/%/', $condicao) !== 1) {
            return [];
        }

        $out = [];
        $somaPct = '0';
        foreach ($parts as $part) {
            if (preg_match('/(\d+(?:[.,]\d+)?)\s*%/u', $part, $m) !== 1) {
                continue;
            }
            $pct = str_replace(',', '.', $m[1]);
            $peso = bcdiv($pct, '100', 8);
            $fold = $this->fold($part);
            $sinal = str_contains($fold, 'sinal')
                || str_contains($fold, 'adiant')
                || str_contains($fold, 'entrada');
            $dias = 0;
            $rotulo = $pct.'%';
            if (preg_match('/(\d+)\s*ddl/i', $part, $dm) === 1) {
                $dias = (int) $dm[1];
                $rotulo .= ' '.$dias.' DDL';
            } elseif (preg_match('/(\d+)\s*dias?\b/i', $part, $dm) === 1) {
                $dias = (int) $dm[1];
                $rotulo .= ' '.$dias.' DDL';
            } elseif (preg_match('/a\s*vista|avista/', $fold) === 1) {
                $rotulo .= ' à vista';
            } elseif ($sinal) {
                $rotulo .= ' sinal';
            }
            $somaPct = bcadd($somaPct, $pct, 4);
            $out[] = $this->spec(count($out) + 1, $dias, $peso, $rotulo, $sinal);
        }

        if ($out === []) {
            return [];
        }

        if (bccomp($somaPct, '0', 4) <= 0) {
            return [];
        }

        return $out;
    }

    /**
     * @return ParcelaSpec
     */
    private function spec(int $parcela, int $dias, string $peso, string $rotulo, bool $sinal): array
    {
        return [
            'parcela' => $parcela,
            'dias' => $dias,
            'peso' => $peso,
            'rotulo' => $rotulo,
            'sinal' => $sinal,
        ];
    }

    private function fold(string $s): string
    {
        $map = [
            'á' => 'a', 'à' => 'a', 'ã' => 'a', 'â' => 'a',
            'é' => 'e', 'ê' => 'e',
            'í' => 'i',
            'ó' => 'o', 'ô' => 'o', 'õ' => 'o',
            'ú' => 'u',
            'ç' => 'c',
        ];

        return strtr(mb_strtolower($s), $map);
    }
}
