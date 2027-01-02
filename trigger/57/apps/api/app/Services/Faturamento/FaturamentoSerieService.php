<?php

namespace App\Services\Faturamento;

use App\Models\Faturamento;
use Carbon\Carbon;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Série gerencial de faturamento — só leitura.
 * FAT confirmado · data comercial em America/Sao_Paulo · quantidade = mercadoria da venda.
 */
final class FaturamentoSerieService
{
    public const FUSO = 'America/Sao_Paulo';

    /** @var list<string> */
    public const AGRUPAMENTOS = ['diario', 'mensal', 'quadrimestral', 'ano'];

    /** @var array<string, int> */
    private const TETO_BUCKETS = [
        'diario' => 366,
        'mensal' => 60,
        'quadrimestral' => 40,
        'ano' => 20,
    ];

    /**
     * @param  array{de?: ?string, ate?: ?string, agrupar?: ?string, fat?: ?string, nf?: ?string, produto_id?: mixed, unidade?: ?string}  $filtros
     * @return array<string, mixed>
     */
    public function serie(array $filtros): array
    {
        $agrupar = $this->agrupar($filtros['agrupar'] ?? null);
        [$de, $ate] = $this->janela($agrupar, $filtros['de'] ?? null, $filtros['ate'] ?? null);
        $this->assertTeto($agrupar, $de, $ate);

        $fatStatus = strtoupper(trim((string) ($filtros['fat'] ?? 'CONFIRMADO')));
        if (! in_array($fatStatus, ['CONFIRMADO', 'ESTORNADO'], true)) {
            $fatStatus = 'CONFIRMADO';
        }
        $nf = strtoupper(trim((string) ($filtros['nf'] ?? '')));
        $produtoId = isset($filtros['produto_id']) && $filtros['produto_id'] !== '' && $filtros['produto_id'] !== null
            ? (int) $filtros['produto_id']
            : null;
        $unidade = strtoupper(trim((string) ($filtros['unidade'] ?? '')));
        $recorteLinha = $produtoId !== null || $unidade !== '';

        [$inicioUtc, $fimUtc] = $this->intervaloUtc($de, $ate);

        $fatsPeriodo = $this->consultaPeriodo($inicioUtc, $fimUtc, $nf)->get();
        $fatsSerie = $fatsPeriodo->where('status', $fatStatus)->values();
        $fatsEstornados = $fatsPeriodo->where('status', 'ESTORNADO')->values();

        $itensPorVenda = $this->itensPorVenda(
            $fatsPeriodo->pluck('venda_id')->unique()->filter()->all(),
            $produtoId,
            $unidade !== '' ? $unidade : null,
        );
        $itensCatalogo = $this->itensPorVenda(
            $fatsPeriodo->pluck('venda_id')->unique()->filter()->all(),
            null,
            null,
        );

        $buckets = $this->buckets($agrupar, $de, $ate);
        $mapa = [];
        foreach ($buckets as $b) {
            $mapa[$b['periodo']] = [
                'periodo' => $b['periodo'],
                'rotulo' => $b['rotulo'],
                'fats' => 0,
                'quantidade' => '0.000000',
                'rolos' => 0,
                'valor' => '0.00',
            ];
        }

        $rolosPorVenda = $this->rolosPorVenda(
            $fatsPeriodo->pluck('venda_id')->unique()->filter()->all(),
            $produtoId,
            $unidade !== '' ? $unidade : null,
        );

        $totalFats = 0;
        $totalQtde = '0.000000';
        $totalRolos = 0;
        $totalValor = '0.00';
        $unidades = [];

        foreach ($fatsSerie as $fat) {
            $quando = $this->quandoLocal($fat);
            if ($quando === null) {
                continue;
            }
            $chave = $this->chavePeriodo($quando, $agrupar);
            if (! isset($mapa[$chave])) {
                continue;
            }
            if ($recorteLinha && ! isset($itensPorVenda[(int) $fat->venda_id])) {
                continue;
            }
            $linhas = $itensPorVenda[(int) $fat->venda_id] ?? ['quantidade' => '0.000000', 'valor' => '0.00', 'unidades' => []];
            $valor = $recorteLinha ? $linhas['valor'] : $this->dinheiro($fat->total);
            $qtde = $linhas['quantidade'];
            $rolos = $rolosPorVenda[(int) $fat->venda_id] ?? 0;

            $mapa[$chave]['fats']++;
            $mapa[$chave]['quantidade'] = bcadd($mapa[$chave]['quantidade'], $qtde, 6);
            $mapa[$chave]['rolos'] += $rolos;
            $mapa[$chave]['valor'] = bcadd($mapa[$chave]['valor'], $valor, 2);

            $totalFats++;
            $totalQtde = bcadd($totalQtde, $qtde, 6);
            $totalRolos += $rolos;
            $totalValor = bcadd($totalValor, $valor, 2);
            foreach ($linhas['unidades'] as $u) {
                $unidades[$u] = true;
            }
        }

        $porUnidade = $this->quantidadesPorUnidade($fatsSerie, $produtoId, $unidade !== '' ? $unidade : null);
        $unidadesLista = array_keys($unidades);
        sort($unidadesLista);
        $comparavel = count($unidadesLista) <= 1;
        $unidadeUnica = $comparavel ? ($unidadesLista[0] ?? ($unidade !== '' ? $unidade : null)) : null;

        $estornado = '0.00';
        foreach ($fatsEstornados as $fat) {
            if ($recorteLinha) {
                if (! isset($itensPorVenda[(int) $fat->venda_id])) {
                    continue;
                }
                $estornado = bcadd($estornado, $itensPorVenda[(int) $fat->venda_id]['valor'], 2);
            } else {
                $estornado = bcadd($estornado, $this->dinheiro($fat->total), 2);
            }
        }

        $ticket = $totalFats > 0
            ? bcdiv($totalValor, (string) $totalFats, 2)
            : '0.00';

        return [
            'de' => $de->toDateString(),
            'ate' => $ate->toDateString(),
            'agrupar' => $agrupar,
            'fat' => $fatStatus,
            'nf' => $nf !== '' ? $nf : null,
            'produto_id' => $produtoId,
            'unidade' => $unidade !== '' ? $unidade : $unidadeUnica,
            'eixo_valor' => $recorteLinha ? 'linhas' : 'fat',
            'quantidade_comparavel' => $comparavel,
            'unidade_rotulo' => $unidadeUnica,
            'totais' => [
                'fats' => $totalFats,
                'quantidade' => $comparavel ? $this->quantidade($totalQtde) : null,
                'rolos' => $totalRolos,
                'valor' => $this->dinheiro($totalValor),
                'estornado' => $this->dinheiro($estornado),
                'ticket_medio' => $ticket,
            ],
            'unidades' => $this->unidadesCatalogo($itensCatalogo),
            'quantidades_por_unidade' => $porUnidade,
            'produtos' => $this->produtosCatalogo($itensCatalogo),
            'serie' => array_map(function (array $row) use ($comparavel) {
                return [
                    'periodo' => $row['periodo'],
                    'rotulo' => $row['rotulo'],
                    'fats' => $row['fats'],
                    'quantidade' => $comparavel ? $this->quantidade($row['quantidade']) : null,
                    'rolos' => (int) $row['rolos'],
                    'valor' => $this->dinheiro($row['valor']),
                ];
            }, array_values($mapa)),
        ];
    }

    private function agrupar(mixed $valor): string
    {
        $agrupar = strtolower(trim((string) ($valor ?: 'mensal')));

        return in_array($agrupar, self::AGRUPAMENTOS, true) ? $agrupar : 'mensal';
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function janela(string $agrupar, mixed $de, mixed $ate): array
    {
        $hoje = now(self::FUSO)->startOfDay();
        $deOk = is_string($de) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $de) === 1;
        $ateOk = is_string($ate) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $ate) === 1;

        if ($deOk || $ateOk) {
            $inicio = $deOk ? Carbon::parse($de, self::FUSO)->startOfDay() : $hoje->copy();
            $fim = $ateOk ? Carbon::parse($ate, self::FUSO)->startOfDay() : $hoje->copy();
        } else {
            [$inicio, $fim] = $this->janelaPadrao($agrupar, $hoje);
        }

        if ($fim->lt($inicio)) {
            throw ValidationException::withMessages([
                'ate' => ['A data final precisa ser igual ou posterior à data inicial.'],
            ]);
        }

        return [$inicio, $fim];
    }

    /**
     * @return array{0: Carbon, 1: Carbon}
     */
    private function janelaPadrao(string $agrupar, Carbon $hoje): array
    {
        return match ($agrupar) {
            'diario' => [$hoje->copy()->subDays(29), $hoje->copy()],
            'quadrimestral' => [$this->inicioQuadrimestre($hoje)->subMonths(28), $hoje->copy()],
            'ano' => [$hoje->copy()->startOfYear()->subYears(4), $hoje->copy()],
            default => [$hoje->copy()->startOfMonth()->subMonths(11), $hoje->copy()->endOfMonth()->startOfDay()],
        };
    }

    private function assertTeto(string $agrupar, Carbon $de, Carbon $ate): void
    {
        $n = count($this->buckets($agrupar, $de, $ate));
        $teto = self::TETO_BUCKETS[$agrupar];
        if ($n > $teto) {
            throw ValidationException::withMessages([
                'ate' => ["O período é longo demais para o agrupamento {$agrupar} (máximo {$teto} faixas)."],
            ]);
        }
    }

    /**
     * @return array{0: string, 1: string}
     */
    private function intervaloUtc(Carbon $de, Carbon $ate): array
    {
        return [
            $de->copy()->startOfDay()->utc()->format('Y-m-d H:i:s'),
            $ate->copy()->endOfDay()->utc()->format('Y-m-d H:i:s'),
        ];
    }

    /**
     * @return Builder<Faturamento>
     */
    private function consultaPeriodo(string $inicioUtc, string $fimUtc, string $nf): Builder
    {
        $q = Faturamento::query()
            ->whereRaw('COALESCE(confirmado_em, created_at) >= ?', [$inicioUtc])
            ->whereRaw('COALESCE(confirmado_em, created_at) <= ?', [$fimUtc]);

        if (in_array($nf, ['PLANEJADO', 'AUTORIZADO', 'PROCESSANDO', 'REJEITADO', 'ERRO', 'CANCELADO', 'STUB'], true)) {
            $q->whereHas('dfs', fn (Builder $d) => $d->where('status', $nf));
        }

        return $q;
    }

    /**
     * @param  list<int|string>  $vendaIds
     * @return array<int, array{quantidade: string, valor: string, unidades: list<string>, produtos: list<array{id: int, codigo: string, descricao: string, unidade: string}>}>
     */
    private function itensPorVenda(array $vendaIds, ?int $produtoId, ?string $unidade): array
    {
        if ($vendaIds === []) {
            return [];
        }

        $q = DB::table('venda_itens')
            ->join('produtos', 'produtos.id', '=', 'venda_itens.produto_id')
            ->whereIn('venda_itens.venda_id', $vendaIds)
            ->select([
                'venda_itens.venda_id',
                'venda_itens.produto_id',
                'venda_itens.qtde',
                'venda_itens.total',
                'produtos.codigo',
                'produtos.descricao',
                'produtos.unidade_interna',
                'produtos.unidade_comercial',
            ]);

        if ($produtoId !== null) {
            $q->where('venda_itens.produto_id', $produtoId);
        }
        if ($unidade !== null && $unidade !== '') {
            $q->where(function ($w) use ($unidade) {
                $w->where('produtos.unidade_interna', $unidade)
                    ->orWhere(function ($x) use ($unidade) {
                        $x->where(function ($y) {
                            $y->whereNull('produtos.unidade_interna')->orWhere('produtos.unidade_interna', '');
                        })->where('produtos.unidade_comercial', $unidade);
                    });
            });
        }

        $out = [];
        foreach ($q->get() as $row) {
            $vendaId = (int) $row->venda_id;
            $un = strtoupper(trim((string) ($row->unidade_interna ?: $row->unidade_comercial ?: 'UN'))) ?: 'UN';
            $out[$vendaId] ??= [
                'quantidade' => '0.000000',
                'valor' => '0.00',
                'unidades' => [],
                'produtos' => [],
            ];
            $out[$vendaId]['quantidade'] = bcadd($out[$vendaId]['quantidade'], (string) $row->qtde, 6);
            $out[$vendaId]['valor'] = bcadd($out[$vendaId]['valor'], $this->dinheiro($row->total), 2);
            if (! in_array($un, $out[$vendaId]['unidades'], true)) {
                $out[$vendaId]['unidades'][] = $un;
            }
            $pid = (int) $row->produto_id;
            $out[$vendaId]['produtos'][$pid] = [
                'id' => $pid,
                'codigo' => (string) $row->codigo,
                'descricao' => (string) $row->descricao,
                'unidade' => $un,
            ];
        }

        return $out;
    }

    /**
     * Rolos físicos da venda (ADR_015). 1 vínculo = 1 rolo; não soma com etiquetas.
     *
     * @param  list<int|string>  $vendaIds
     * @return array<int, int>
     */
    private function rolosPorVenda(array $vendaIds, ?int $produtoId, ?string $unidade): array
    {
        if ($vendaIds === []) {
            return [];
        }

        $q = DB::table('venda_item_volumes')
            ->join('venda_itens', 'venda_itens.id', '=', 'venda_item_volumes.venda_item_id')
            ->join('produtos', 'produtos.id', '=', 'venda_itens.produto_id')
            ->whereIn('venda_itens.venda_id', $vendaIds)
            ->selectRaw('venda_itens.venda_id, COUNT(*) as rolos')
            ->groupBy('venda_itens.venda_id');

        if ($produtoId !== null) {
            $q->where('venda_itens.produto_id', $produtoId);
        }
        if ($unidade !== null && $unidade !== '') {
            $q->where(function ($w) use ($unidade) {
                $w->where('produtos.unidade_interna', $unidade)
                    ->orWhere(function ($x) use ($unidade) {
                        $x->where(function ($y) {
                            $y->whereNull('produtos.unidade_interna')->orWhere('produtos.unidade_interna', '');
                        })->where('produtos.unidade_comercial', $unidade);
                    });
            });
        }

        $out = [];
        foreach ($q->get() as $row) {
            $out[(int) $row->venda_id] = (int) $row->rolos;
        }

        return $out;
    }

    /**
     * @param  \Illuminate\Support\Collection<int, Faturamento>  $fats
     * @return list<array{unidade: string, quantidade: string}>
     */
    private function quantidadesPorUnidade($fats, ?int $produtoId, ?string $unidade): array
    {
        $acc = [];
        $vendaIds = $fats->pluck('venda_id')->unique()->filter()->all();
        if ($vendaIds === []) {
            return [];
        }

        $q = DB::table('venda_itens')
            ->join('produtos', 'produtos.id', '=', 'venda_itens.produto_id')
            ->whereIn('venda_itens.venda_id', $vendaIds)
            ->select([
                'venda_itens.qtde',
                'venda_itens.produto_id',
                'produtos.unidade_interna',
                'produtos.unidade_comercial',
            ]);
        if ($produtoId !== null) {
            $q->where('venda_itens.produto_id', $produtoId);
        }

        foreach ($q->get() as $row) {
            $un = strtoupper(trim((string) ($row->unidade_interna ?: $row->unidade_comercial ?: 'UN'))) ?: 'UN';
            if ($unidade !== null && $un !== $unidade) {
                continue;
            }
            $acc[$un] = bcadd($acc[$un] ?? '0.000000', (string) $row->qtde, 6);
        }

        ksort($acc);

        return array_map(
            fn (string $un, string $qtde) => ['unidade' => $un, 'quantidade' => $this->quantidade($qtde)],
            array_keys($acc),
            array_values($acc),
        );
    }

    /**
     * @param  array<int, array{produtos: array<int, array{id: int, codigo: string, descricao: string, unidade: string}>}>  $itens
     * @return list<array{id: int, codigo: string, descricao: string, unidade: string}>
     */
    private function produtosCatalogo(array $itens): array
    {
        $mapa = [];
        foreach ($itens as $bloco) {
            foreach ($bloco['produtos'] as $p) {
                $mapa[$p['id']] = $p;
            }
        }
        $lista = array_values($mapa);
        usort($lista, fn (array $a, array $b) => strcasecmp($a['codigo'], $b['codigo']));

        return $lista;
    }

    /**
     * @param  array<int, array{unidades: list<string>}>  $itens
     * @return list<string>
     */
    private function unidadesCatalogo(array $itens): array
    {
        $set = [];
        foreach ($itens as $bloco) {
            foreach ($bloco['unidades'] as $u) {
                $set[$u] = true;
            }
        }
        $lista = array_keys($set);
        sort($lista);

        return $lista;
    }

    /**
     * @return list<array{periodo: string, rotulo: string}>
     */
    private function buckets(string $agrupar, Carbon $de, Carbon $ate): array
    {
        $out = [];
        if ($agrupar === 'diario') {
            $cursor = $de->copy()->startOfDay();
            $fim = $ate->copy()->startOfDay();
            while ($cursor->lte($fim)) {
                $out[] = ['periodo' => $cursor->toDateString(), 'rotulo' => $cursor->format('d/m')];
                $cursor->addDay();
            }

            return $out;
        }

        if ($agrupar === 'mensal') {
            $meses = ['jan', 'fev', 'mar', 'abr', 'mai', 'jun', 'jul', 'ago', 'set', 'out', 'nov', 'dez'];
            $cursor = $de->copy()->startOfMonth();
            $fim = $ate->copy()->startOfMonth();
            while ($cursor->lte($fim)) {
                $out[] = [
                    'periodo' => $cursor->format('Y-m'),
                    'rotulo' => $meses[$cursor->month - 1].'/'.$cursor->format('Y'),
                ];
                $cursor->addMonth();
            }

            return $out;
        }

        if ($agrupar === 'quadrimestral') {
            $cursor = $this->inicioQuadrimestre($de);
            $fim = $this->inicioQuadrimestre($ate);
            while ($cursor->lte($fim)) {
                $n = intdiv($cursor->month - 1, 4) + 1;
                $out[] = [
                    'periodo' => $cursor->format('Y').'-Q'.$n,
                    'rotulo' => $n.'º quad/'.$cursor->format('Y'),
                ];
                $cursor->addMonths(4);
            }

            return $out;
        }

        $cursor = $de->copy()->startOfYear();
        $fim = $ate->copy()->startOfYear();
        while ($cursor->lte($fim)) {
            $out[] = ['periodo' => $cursor->format('Y'), 'rotulo' => $cursor->format('Y')];
            $cursor->addYear();
        }

        return $out;
    }

    private function chavePeriodo(Carbon $local, string $agrupar): string
    {
        return match ($agrupar) {
            'diario' => $local->toDateString(),
            'mensal' => $local->format('Y-m'),
            'quadrimestral' => $local->format('Y').'-Q'.(intdiv($local->month - 1, 4) + 1),
            default => $local->format('Y'),
        };
    }

    private function inicioQuadrimestre(Carbon $dia): Carbon
    {
        $mes = (intdiv($dia->month - 1, 4) * 4) + 1;

        return $dia->copy()->startOfYear()->month($mes)->startOfMonth();
    }

    private function quandoLocal(Faturamento $fat): ?Carbon
    {
        $raw = $fat->confirmado_em ?? $fat->created_at;
        if ($raw === null) {
            return null;
        }

        return Carbon::parse($raw)->timezone(self::FUSO);
    }

    private function dinheiro(mixed $valor): string
    {
        return number_format((float) $valor, 2, '.', '');
    }

    private function quantidade(mixed $valor): string
    {
        $n = bcadd((string) $valor, '0', 6);

        return rtrim(rtrim($n, '0'), '.') ?: '0';
    }
}
