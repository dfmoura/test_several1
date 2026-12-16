<?php

namespace App\Support;

use App\Models\Orcamento;
use Illuminate\Validation\ValidationException;

/**
 * Composição operacional dos modelos (artes) do ORC.
 *
 * O motor de preço usa apenas o escalar `modelos` (setup/perda).
 * Esta composição (nome + % da quantidade + valor_arte cotado + arte_url opcional + tintas)
 * viaja no input_snapshot para PED/OP. Fonte da verdade = matriz de quantidades;
 * sem matriz: equal-split inteiro se % canônicos iguais; senão floor(Q×pct/100) + resto no último.
 * Σ valor_arte entra no total comercial pós-motor (como faca nova) — não em R1–R20.
 * arte_url é só visualização (http(s) ou orc-arte:…) — fora do motor.
 * tintas[] = nomes das cores da arte (spec comercial/operacional) — fora de R1–R20.
 * natureza = Novo / Repetição / Repetição c/ alteração por arte (escolha manual). Fora do motor
 *   e ≠ linhagem documental do ORC (ADR_ORC_LINHAGEM_COMERCIAL).
 * decisao / decidido_em = aceite do cliente por modelo (link público). Fora do motor.
 * Quem grava a decisão é o link; o salvamento comercial só preserva se nome, figura e cores não mudaram.
 */
final class ModelosComposicao
{
    public const TOLERANCIA_SOMA = 0.01;

    public const TINTAS_MAX = 12;

    public const TINTA_MAX_CHARS = 40;

    public const NATUREZA_NOVO = 'NOVO';

    public const NATUREZA_REPETICAO = 'REPETICAO';

    public const NATUREZA_REPETICAO_ALTERADA = 'REPETICAO_ALTERADA';

    public const DECISAO_APROVADO = 'APROVADO';

    public const DECISAO_REPROVADO = 'REPROVADO';

    /** @return list<string> */
    public static function naturezasValidas(): array
    {
        return [
            self::NATUREZA_NOVO,
            self::NATUREZA_REPETICAO,
            self::NATUREZA_REPETICAO_ALTERADA,
        ];
    }

    public static function normalizarNatureza(mixed $raw, ?int $modeloIdx = null): string
    {
        $v = strtoupper(trim((string) ($raw ?? '')));
        if ($v === '') {
            return self::NATUREZA_NOVO;
        }
        if (in_array($v, self::naturezasValidas(), true)) {
            return $v;
        }

        $prefix = $modeloIdx === null
            ? 'modelos_composicao.natureza'
            : "modelos_composicao.{$modeloIdx}.natureza";

        throw ValidationException::withMessages([
            $prefix => ['Natureza do modelo: use Novo, Repetição ou Repetição c/ alteração.'],
        ]);
    }

    /**
     * Garante `modelos_composicao` coerente com `modelos`.
     * Ausente → equal-split legado (API/testes). Presente → valida estritamente.
     *
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    public static function ensureInPayload(array $data): array
    {
        $n = max(1, (int) ($data['modelos'] ?? 1));
        $data['modelos'] = $n;

        $raw = $data['modelos_composicao'] ?? null;
        if ($raw === null || $raw === [] || ! is_array($raw)) {
            $data['modelos_composicao'] = self::equalSplit($n);

            return $data;
        }

        $data['modelos_composicao'] = self::normalizeAndAssert($raw, $n);

        if (array_key_exists('modelos_composicao_quantidades', $data)) {
            $data['modelos_composicao_quantidades'] = self::normalizeQuantidadesMatriz(
                $data['modelos_composicao_quantidades'] ?? null,
                is_array($data['faixas'] ?? null) ? $data['faixas'] : [],
                $n,
            );
            $data['modelos_composicao'] = self::syncPercentualReferencia(
                $data['modelos_composicao'],
                is_array($data['faixas'] ?? null) ? $data['faixas'] : [],
                $data['modelos_composicao_quantidades'],
            );
        }

        return $data;
    }

    /**
     * @param  array<int, mixed>  $raw
     * @return list<array{ordem: int, nome: string, percentual: float, valor_arte: float, arte_url: ?string, tintas: list<string>, natureza: string}>
     */
    public static function normalizeAndAssert(array $raw, int $modelos): array
    {
        if (count($raw) !== $modelos) {
            throw ValidationException::withMessages([
                'modelos_composicao' => [
                    "Informe exatamente {$modelos} modelo(s) na composição (um por arte).",
                ],
            ]);
        }

        $out = [];
        $soma = 0.0;

        foreach (array_values($raw) as $i => $row) {
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    'modelos_composicao' => ['Cada modelo deve ter nome e percentual.'],
                ]);
            }

            $nome = trim((string) ($row['nome'] ?? ''));
            if ($nome === '') {
                throw ValidationException::withMessages([
                    "modelos_composicao.{$i}.nome" => ['Informe o nome/identificação do modelo (arte).'],
                ]);
            }
            if (mb_strlen($nome) > 120) {
                throw ValidationException::withMessages([
                    "modelos_composicao.{$i}.nome" => ['Nome do modelo: máximo 120 caracteres.'],
                ]);
            }

            $pct = round((float) ($row['percentual'] ?? 0), 4);
            if ($pct <= 0 || $pct > 100) {
                throw ValidationException::withMessages([
                    "modelos_composicao.{$i}.percentual" => [
                        'Percentual de cada modelo deve ser > 0 e ≤ 100.',
                    ],
                ]);
            }

            $valorArte = round(max(0.0, (float) ($row['valor_arte'] ?? 0)), 2);
            $arteUrl = ArteModeloUrl::normalize($row['arte_url'] ?? null);
            if (($row['arte_url'] ?? null) !== null && trim((string) $row['arte_url']) !== '' && $arteUrl === null) {
                throw ValidationException::withMessages([
                    "modelos_composicao.{$i}.arte_url" => [
                        'Arte do modelo: use http(s) ou arquivo enviado pelo sistema.',
                    ],
                ]);
            }

            $tintas = self::normalizeTintas($row['tintas'] ?? [], $i);
            $natureza = self::normalizarNatureza($row['natureza'] ?? null, $i);

            $soma += $pct;
            $out[] = [
                'ordem' => $i + 1,
                'nome' => $nome,
                'percentual' => $pct,
                'valor_arte' => $valorArte,
                'arte_url' => $arteUrl,
                'tintas' => $tintas,
                'natureza' => $natureza,
            ];
        }

        if (abs($soma - 100.0) > self::TOLERANCIA_SOMA) {
            throw ValidationException::withMessages([
                'modelos_composicao' => [
                    sprintf(
                        'A soma dos percentuais dos modelos deve ser 100%% (atual: %s%%).',
                        rtrim(rtrim(number_format($soma, 4, '.', ''), '0'), '.')
                    ),
                ],
            ]);
        }

        // Corrige drift de arredondamento no último (mantém soma canônica 100).
        if (count($out) > 0 && abs($soma - 100.0) > 0) {
            $ajuste = 100.0 - ($soma - $out[count($out) - 1]['percentual']);
            $out[count($out) - 1]['percentual'] = round($ajuste, 4);
        }

        return $out;
    }

    /**
     * Equal-split sem nomes (legado / preview sem detalhe).
     *
     * @return list<array{ordem: int, nome: string, percentual: float, valor_arte: float, arte_url: ?string, tintas: list<string>, natureza: string}>
     */
    public static function equalSplit(int $modelos): array
    {
        $n = max(1, $modelos);
        $pcts = self::equalSplitPercentuais($n);
        $out = [];
        for ($i = 0; $i < $n; $i++) {
            $out[] = [
                'ordem' => $i + 1,
                'nome' => '',
                'percentual' => $pcts[$i],
                'valor_arte' => 0.0,
                'arte_url' => null,
                'tintas' => [],
                'natureza' => self::NATUREZA_NOVO,
            ];
        }

        return $out;
    }

    /**
     * % equal-split canônico (2 casas nos primeiros; último fecha 100).
     *
     * @return list<float>
     */
    public static function equalSplitPercentuais(int $modelos): array
    {
        $n = max(1, $modelos);
        $base = floor((10000 / $n)) / 100;
        $out = [];
        $acc = 0.0;
        for ($i = 0; $i < $n; $i++) {
            $pct = $i === $n - 1 ? round(100.0 - $acc, 4) : $base;
            $acc += $pct;
            $out[] = $pct;
        }

        return $out;
    }

    /**
     * Equal-split inteiro puro; resto no último modelo.
     *
     * @return list<int>
     */
    private static function equalSplitQuantidadesPlain(int $quantidadeTotal, int $modelos): array
    {
        $total = max(0, $quantidadeTotal);
        $n = max(1, $modelos);
        if ($n === 1) {
            return [$total];
        }

        $base = intdiv($total, $n);
        $qs = array_fill(0, $n, $base);
        $qs[$n - 1] = $total - $base * ($n - 1);

        return $qs;
    }

    /**
     * Equal-split de etiquetas.
     * Com etiq/rolo ≥ 1 e rolos cheios ≥ N artes: reparte rolos cheios
     * (ex.: 25000÷3÷1000 → [8000,8000,9000]); resto parcial no último.
     * Sem rolos suficientes por arte → equal-split puro (ex.: 30000÷3 → 10000×3).
     *
     * @return list<int>
     */
    public static function equalSplitQuantidades(
        int $quantidadeTotal,
        int $modelos,
        ?int $etiqPorRolo = null,
    ): array {
        $total = max(0, $quantidadeTotal);
        $n = max(1, $modelos);
        if ($n === 1) {
            return [$total];
        }

        $e = max(0, (int) ($etiqPorRolo ?? 0));
        if ($e >= 1 && $total > 0) {
            $nFullRolls = intdiv($total, $e);
            $partial = $total % $e;
            if ($nFullRolls >= $n) {
                $rolls = self::equalSplitQuantidadesPlain($nFullRolls, $n);
                $qs = [];
                foreach ($rolls as $r) {
                    $qs[] = $r * $e;
                }
                $qs[$n - 1] += $partial;
                $ok = true;
                foreach ($qs as $q) {
                    if ($q <= 0) {
                        $ok = false;
                        break;
                    }
                }
                if ($ok) {
                    return $qs;
                }
            }
        }

        return self::equalSplitQuantidadesPlain($total, $n);
    }

    /**
     * % bate com o equal-split canônico → preferir inteiros.
     *
     * @param  list<array{percentual?: float|int|string}>  $composicao
     */
    public static function isEqualSplitIntent(array $composicao): bool
    {
        $rows = array_values($composicao);
        $n = count($rows);
        if ($n <= 1) {
            return true;
        }

        $expected = self::equalSplitPercentuais($n);
        foreach ($rows as $i => $r) {
            $pct = (float) ($r['percentual'] ?? 0);
            if (abs($pct - ($expected[$i] ?? 0.0)) >= 0.011) {
                return false;
            }
        }

        return true;
    }

    /**
     * Cores nomeadas da arte (tags). Fora do motor / preço.
     * Ausente ou vazio = []. Duplicata no mesmo modelo (sem maiúscula) some.
     *
     * @return list<string>
     */
    public static function normalizeTintas(mixed $raw, ?int $modeloIdx = null): array
    {
        $prefix = $modeloIdx === null
            ? 'modelos_composicao.tintas'
            : "modelos_composicao.{$modeloIdx}.tintas";

        if ($raw === null || $raw === '') {
            return [];
        }

        if (is_string($raw)) {
            $raw = preg_split('/[,;\n]+/u', $raw) ?: [];
        }

        if (! is_array($raw)) {
            throw ValidationException::withMessages([
                $prefix => ['Informe as cores da arte como lista de nomes.'],
            ]);
        }

        $seen = [];
        $out = [];
        foreach (array_values($raw) as $item) {
            if ($item === null || $item === '') {
                continue;
            }
            if (! is_scalar($item)) {
                throw ValidationException::withMessages([
                    $prefix => ['Cada cor da arte deve ser um nome curto.'],
                ]);
            }

            $nome = trim((string) preg_replace('/\s+/u', ' ', (string) $item));
            if ($nome === '') {
                continue;
            }
            if (mb_strlen($nome) > self::TINTA_MAX_CHARS) {
                throw ValidationException::withMessages([
                    $prefix => [
                        sprintf('Cada cor da arte: máximo %d caracteres.', self::TINTA_MAX_CHARS),
                    ],
                ]);
            }

            $key = mb_strtolower($nome);
            if (isset($seen[$key])) {
                continue;
            }
            $seen[$key] = true;
            $out[] = $nome;

            if (count($out) > self::TINTAS_MAX) {
                throw ValidationException::withMessages([
                    $prefix => [
                        sprintf('No máximo %d cores por modelo.', self::TINTAS_MAX),
                    ],
                ]);
            }
        }

        return $out;
    }

    /**
     * Soma comercial das artes cotadas (add-on pós-motor; não entra em R1–R20).
     *
     * @param  list<array{valor_arte?: float|int|string|null}>|mixed  $composicao
     */
    public static function somaValorArte(mixed $composicao): float
    {
        if (! is_array($composicao) || $composicao === []) {
            return 0.0;
        }

        $soma = 0.0;
        foreach ($composicao as $row) {
            if (! is_array($row)) {
                continue;
            }
            $soma += max(0.0, (float) ($row['valor_arte'] ?? 0));
        }

        return round($soma, 2);
    }

    public static function normalizarDecisao(mixed $raw): ?string
    {
        $v = strtoupper(trim((string) $raw));

        return in_array($v, [self::DECISAO_APROVADO, self::DECISAO_REPROVADO], true) ? $v : null;
    }

    /**
     * Identidade que o cliente viu: nome + figura + cores. Preço e quantidade ficam de fora.
     *
     * @param  array<string, mixed>  $row
     */
    public static function identidadeCliente(array $row): string
    {
        $nome = trim((string) ($row['nome'] ?? ''));
        $arte = ArteModeloUrl::normalize($row['arte_url'] ?? null) ?? '';
        $tintas = self::normalizeTintas($row['tintas'] ?? []);

        return $nome."\n".$arte."\n".implode("\n", $tintas);
    }

    /**
     * Copia a decisão já gravada quando a linha não mudou de identidade.
     * Ignora `decisao` vinda do payload comercial.
     *
     * @param  array<string, mixed>  $input
     * @param  array<string, mixed>  $anterior
     * @return array<string, mixed>
     */
    public static function preservarDecisoes(array $input, array $anterior): array
    {
        $novo = $input['modelos_composicao'] ?? null;
        if (! is_array($novo)) {
            return $input;
        }

        $velho = $anterior['modelos_composicao'] ?? null;
        $velho = is_array($velho) ? array_values($velho) : [];
        $out = [];

        foreach (array_values($novo) as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            unset($row['decisao'], $row['decidido_em']);
            $prev = isset($velho[$i]) && is_array($velho[$i]) ? $velho[$i] : null;
            if ($prev !== null && self::identidadeCliente($row) === self::identidadeCliente($prev)) {
                $decisao = self::normalizarDecisao($prev['decisao'] ?? null);
                if ($decisao !== null) {
                    $row['decisao'] = $decisao;
                    $quando = trim((string) ($prev['decidido_em'] ?? ''));
                    if ($quando !== '') {
                        $row['decidido_em'] = $quando;
                    }
                }
            }
            $out[] = $row;
        }

        $input['modelos_composicao'] = $out;

        return $input;
    }

    /**
     * @param  list<array<string, mixed>>  $composicao
     * @return list<array<string, mixed>>
     */
    public static function aplicarDecisao(array $composicao, int $modeloOrdem, string $acao): array
    {
        $acao = self::normalizarDecisao($acao);
        if ($acao === null) {
            throw ValidationException::withMessages([
                'acao' => ['Informe APROVAR ou REPROVAR.'],
            ]);
        }

        $found = false;
        foreach ($composicao as $i => $row) {
            if (! is_array($row)) {
                continue;
            }
            $ordem = (int) ($row['ordem'] ?? $i + 1);
            if ($ordem !== $modeloOrdem) {
                continue;
            }
            if (trim((string) ($row['nome'] ?? '')) === '') {
                throw ValidationException::withMessages([
                    'modelo_ordem' => ['Este modelo ainda não tem nome para o cliente decidir.'],
                ]);
            }
            $composicao[$i]['decisao'] = $acao;
            $composicao[$i]['decidido_em'] = now()->toIso8601String();
            $found = true;
            break;
        }

        if (! $found) {
            throw ValidationException::withMessages([
                'modelo_ordem' => ['Modelo não encontrado nesta proposta.'],
            ]);
        }

        return $composicao;
    }

    /**
     * Conta modelos nomeados. Composição ausente ou sem nome não trava o aceite legado.
     *
     * @return array{total: int, aprovados: int, reprovados: int, pendentes: int}
     */
    public static function contarDecisoes(Orcamento $orcamento): array
    {
        $orcamento->loadMissing('itens');
        $fontes = [];
        if ($orcamento->itens->isNotEmpty()) {
            foreach ($orcamento->itens as $item) {
                $fontes[] = $item->input_snapshot;
            }
        } else {
            $fontes[] = $orcamento->input_snapshot;
        }

        $aprovados = 0;
        $reprovados = 0;
        $pendentes = 0;

        foreach ($fontes as $snap) {
            $rows = is_array($snap) ? ($snap['modelos_composicao'] ?? null) : null;
            if (! is_array($rows)) {
                continue;
            }
            foreach ($rows as $row) {
                if (! is_array($row) || trim((string) ($row['nome'] ?? '')) === '') {
                    continue;
                }
                $decisao = self::normalizarDecisao($row['decisao'] ?? null);
                if ($decisao === self::DECISAO_APROVADO) {
                    $aprovados++;
                } elseif ($decisao === self::DECISAO_REPROVADO) {
                    $reprovados++;
                } else {
                    $pendentes++;
                }
            }
        }

        return [
            'total' => $aprovados + $reprovados + $pendentes,
            'aprovados' => $aprovados,
            'reprovados' => $reprovados,
            'pendentes' => $pendentes,
        ];
    }

    /**
     * Resumo da lista — só depois do envio, quando há modelo nomeado.
     *
     * @return array{total: int, aprovados: int, reprovados: int, pendentes: int}|null
     */
    public static function resumoLista(Orcamento $orcamento): ?array
    {
        if (! in_array($orcamento->status, [
            Orcamento::STATUS_ENVIADO,
            Orcamento::STATUS_VISUALIZADO,
            Orcamento::STATUS_APROVADO,
            Orcamento::STATUS_REPROVADO,
        ], true)) {
            return null;
        }

        $contagem = self::contarDecisoes($orcamento);

        return $contagem['total'] > 0 ? $contagem : null;
    }

    /**
     * Aloca quantidade sem matriz: equal-split (com etiq/rolo) se % canônicos iguais;
     * senão floor(Q×pct/100) + resto no último (rateio desigual legado).
     *
     * @param  list<array{ordem?: int, nome?: string, percentual: float|int|string, valor_arte?: float|int|string, arte_url?: string|null, tintas?: list<string>|mixed}>  $composicao
     * @return list<array{ordem: int, nome: string, percentual: float, valor_arte: float, arte_url: ?string, tintas: list<string>, quantidade: int}>
     */
    public static function alocarQuantidades(
        int $quantidadeTotal,
        array $composicao,
        ?int $etiqPorRolo = null,
    ): array {
        $q = max(0, $quantidadeTotal);
        $rows = array_values($composicao);
        $n = count($rows);
        if ($n === 0) {
            return [];
        }

        $qs = self::isEqualSplitIntent($rows)
            ? self::equalSplitQuantidades($q, $n, $etiqPorRolo)
            : null;

        $out = [];
        $alocado = 0;
        for ($i = 0; $i < $n; $i++) {
            $pct = (float) ($rows[$i]['percentual'] ?? 0);
            if ($qs !== null) {
                $qi = $qs[$i];
            } elseif ($i === $n - 1) {
                $qi = $q - $alocado;
            } else {
                $qi = (int) floor(($q * $pct / 100.0) + 1e-9);
                $alocado += $qi;
            }
            $out[] = [
                'ordem' => (int) ($rows[$i]['ordem'] ?? $i + 1),
                'nome' => trim((string) ($rows[$i]['nome'] ?? '')),
                'percentual' => round($pct, 4),
                'valor_arte' => round(max(0.0, (float) ($rows[$i]['valor_arte'] ?? 0)), 2),
                'arte_url' => ArteModeloUrl::normalize($rows[$i]['arte_url'] ?? null),
                'tintas' => self::normalizeTintas($rows[$i]['tintas'] ?? []),
                'natureza' => self::normalizarNatureza($rows[$i]['natureza'] ?? null),
                'quantidade' => max(0, $qi),
            ];
        }

        return $out;
    }

    /**
     * Matriz [faixaIdx][modeloIdx] — quantidades inteiras independentes por escada.
     *
     * @param  list<array{quantidade?: int|float|string|null}>|mixed  $faixas
     * @return list<list<int>>
     */
    public static function normalizeQuantidadesMatriz(mixed $raw, array $faixas, int $modelos): array
    {
        $n = max(1, $modelos);
        $nFaixas = count($faixas);
        if ($nFaixas === 0) {
            return [];
        }

        if (! is_array($raw)) {
            throw ValidationException::withMessages([
                'modelos_composicao_quantidades' => ['Informe a matriz de quantidades por faixa.'],
            ]);
        }

        $out = [];
        for ($fi = 0; $fi < $nFaixas; $fi++) {
            $total = max(0, (int) floor((float) ($faixas[$fi]['quantidade'] ?? 0)));
            $row = $raw[$fi] ?? null;
            if (! is_array($row)) {
                throw ValidationException::withMessages([
                    "modelos_composicao_quantidades.{$fi}" => ['Informe as quantidades dos modelos nesta faixa.'],
                ]);
            }
            if (count($row) !== $n) {
                throw ValidationException::withMessages([
                    "modelos_composicao_quantidades.{$fi}" => ["Informe exatamente {$n} quantidade(s) nesta faixa."],
                ]);
            }

            $qs = [];
            for ($mi = 0; $mi < $n; $mi++) {
                $qs[] = max(0, (int) floor((float) ($row[$mi] ?? 0)));
            }
            $qs = self::reconciliarLinhaQuantidades($qs, $total);

            if ($total > 0) {
                $soma = array_sum($qs);
                if ($soma !== $total) {
                    throw ValidationException::withMessages([
                        "modelos_composicao_quantidades.{$fi}" => [
                            sprintf(
                                'Faixa %d: soma dos modelos (%d) difere do total (%d).',
                                $fi + 1,
                                $soma,
                                $total,
                            ),
                        ],
                    ]);
                }
                foreach ($qs as $mi => $q) {
                    if ($q <= 0) {
                        throw ValidationException::withMessages([
                            "modelos_composicao_quantidades.{$fi}.{$mi}" => [
                                sprintf('Modelo %d: quantidade deve ser > 0 na faixa %d.', $mi + 1, $fi + 1),
                            ],
                        ]);
                    }
                }
            }

            $out[] = $qs;
        }

        return $out;
    }

    /**
     * @param  list<int>  $quantidades
     * @return list<int>
     */
    public static function reconciliarLinhaQuantidades(array $quantidades, int $faixaTotal): array
    {
        $total = max(0, $faixaTotal);
        $n = count($quantidades);
        if ($n === 0) {
            return [];
        }
        if ($n === 1) {
            return [$total];
        }

        $qs = array_map(static fn ($q) => max(0, (int) $q), $quantidades);
        $sumEditaveis = array_sum(array_slice($qs, 0, $n - 1));
        $qs[$n - 1] = max(0, $total - $sumEditaveis);

        return $qs;
    }

    /**
     * % de referência (1ª faixa Q>0) — compatibilidade legada / PED.
     *
     * @param  list<array{ordem: int, nome: string, percentual: float, valor_arte: float, arte_url: ?string, tintas?: list<string>}>  $composicao
     * @param  list<array{quantidade?: int|float|string|null}>  $faixas
     * @param  list<list<int>>  $matriz
     * @return list<array{ordem: int, nome: string, percentual: float, valor_arte: float, arte_url: ?string, tintas?: list<string>}>
     */
    public static function syncPercentualReferencia(array $composicao, array $faixas, array $matriz): array
    {
        $n = count($composicao);
        if ($n === 0) {
            return $composicao;
        }

        foreach ($faixas as $fi => $faixa) {
            $total = max(0, (int) floor((float) ($faixa['quantidade'] ?? 0)));
            if ($total <= 0) {
                continue;
            }
            $row = $matriz[$fi] ?? null;
            if (! is_array($row) || count($row) !== $n) {
                continue;
            }

            $pcts = self::percentuaisFromQuantidades($row, $total);
            $out = [];
            foreach ($composicao as $i => $m) {
                $out[] = array_merge($m, ['percentual' => $pcts[$i] ?? $m['percentual']]);
            }

            return $out;
        }

        return $composicao;
    }

    /**
     * @param  list<int>  $quantidades
     * @return list<float>
     */
    public static function percentuaisFromQuantidades(array $quantidades, int $faixaTotal): array
    {
        $total = max(0, $faixaTotal);
        $n = count($quantidades);
        if ($n === 0) {
            return [];
        }
        if ($n === 1) {
            return [100.0];
        }

        $pcts = [];
        $acc = 0.0;
        for ($i = 0; $i < $n; $i++) {
            if ($i === $n - 1) {
                $pcts[] = round(100.0 - $acc, 4);
            } else {
                $q = max(0, (int) $quantidades[$i]);
                $pct = $total > 0 ? round($q / $total * 100, 4) : 0.0;
                $pcts[] = $pct;
                $acc += $pct;
            }
        }

        return $pcts;
    }

    /**
     * Quantidades alocadas para uma faixa — usa matriz quando presente.
     *
     * @param  list<array{ordem?: int, nome?: string, percentual: float|int|string, valor_arte?: float|int|string, arte_url?: string|null, tintas?: list<string>|mixed}>  $composicao
     * @param  list<list<int>>|null  $matriz
     * @return list<array{ordem: int, nome: string, percentual: float, valor_arte: float, arte_url: ?string, tintas: list<string>, quantidade: int}>
     */
    public static function alocarQuantidadesFaixa(
        int $quantidadeTotal,
        array $composicao,
        ?array $matriz = null,
        ?int $faixaIdx = null,
    ): array {
        if ($matriz !== null && $faixaIdx !== null && isset($matriz[$faixaIdx])) {
            $row = $matriz[$faixaIdx];
            $n = count($composicao);
            if (is_array($row) && count($row) === $n) {
                $qs = self::reconciliarLinhaQuantidades($row, $quantidadeTotal);
                $out = [];
                foreach (array_values($composicao) as $i => $r) {
                    $out[] = [
                        'ordem' => (int) ($r['ordem'] ?? $i + 1),
                        'nome' => trim((string) ($r['nome'] ?? '')),
                        'percentual' => round((float) ($r['percentual'] ?? 0), 4),
                        'valor_arte' => round(max(0.0, (float) ($r['valor_arte'] ?? 0)), 2),
                        'arte_url' => ArteModeloUrl::normalize($r['arte_url'] ?? null),
                        'tintas' => self::normalizeTintas($r['tintas'] ?? []),
                        'natureza' => self::normalizarNatureza($r['natureza'] ?? null),
                        'quantidade' => max(0, (int) ($qs[$i] ?? 0)),
                    ];
                }

                return $out;
            }
        }

        return self::alocarQuantidades($quantidadeTotal, $composicao);
    }
}
