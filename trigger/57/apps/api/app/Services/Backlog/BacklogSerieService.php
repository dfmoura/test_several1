<?php

namespace App\Services\Backlog;

use App\Models\BacklogItem;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Série de tempo das demandas concluídas — só leitura.
 * Agrupa pelo fim em America/Sao_Paulo. Abertas ficam de fora do gráfico.
 */
final class BacklogSerieService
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

    public function __construct(private readonly BacklogService $backlog) {}

    /**
     * @param  array{de?: ?string, ate?: ?string, agrupar?: ?string}  $filtros
     * @return array<string, mixed>
     */
    public function serie(array $filtros): array
    {
        $agrupar = $this->agrupar($filtros['agrupar'] ?? null);
        [$de, $ate] = $this->janela($agrupar, $filtros['de'] ?? null, $filtros['ate'] ?? null);
        $this->assertTeto($agrupar, $de, $ate);

        [$inicioUtc, $fimUtc] = $this->intervaloUtc($de, $ate);

        $itens = BacklogItem::query()
            ->whereNotNull('concluido_em')
            ->where('concluido_em', '>=', $inicioUtc)
            ->where('concluido_em', '<=', $fimUtc)
            ->orderBy('concluido_em')
            ->get();

        $buckets = $this->buckets($agrupar, $de, $ate);
        $mapa = [];
        foreach ($buckets as $b) {
            $mapa[$b['periodo']] = [
                'periodo' => $b['periodo'],
                'rotulo' => $b['rotulo'],
                'concluidas' => 0,
                'tempo_segundos' => 0,
            ];
        }

        $totalConcluidas = 0;
        $totalSegundos = 0;

        foreach ($itens as $item) {
            $quando = $this->quandoLocal($item);
            if ($quando === null) {
                continue;
            }
            $chave = $this->chavePeriodo($quando, $agrupar);
            if (! isset($mapa[$chave])) {
                continue;
            }
            $segundos = $this->backlog->tempoSegundos($item) ?? 0;
            $mapa[$chave]['concluidas']++;
            $mapa[$chave]['tempo_segundos'] += $segundos;
            $totalConcluidas++;
            $totalSegundos += $segundos;
        }

        $serie = [];
        foreach ($mapa as $ponto) {
            $serie[] = [
                'periodo' => $ponto['periodo'],
                'rotulo' => $ponto['rotulo'],
                'concluidas' => $ponto['concluidas'],
                'tempo_segundos' => $ponto['tempo_segundos'],
                'tempo_horas' => round($ponto['tempo_segundos'] / 3600, 4),
                'tempo_rotulo' => BacklogService::rotuloTempo($ponto['tempo_segundos']),
            ];
        }

        $medio = $totalConcluidas > 0 ? intdiv($totalSegundos, $totalConcluidas) : 0;

        return [
            'de' => $de->toDateString(),
            'ate' => $ate->toDateString(),
            'agrupar' => $agrupar,
            'totais' => [
                'concluidas' => $totalConcluidas,
                'tempo_segundos' => $totalSegundos,
                'tempo_horas' => round($totalSegundos / 3600, 4),
                'tempo_rotulo' => BacklogService::rotuloTempo($totalSegundos),
                'tempo_medio_segundos' => $medio,
                'tempo_medio_rotulo' => $totalConcluidas > 0 ? BacklogService::rotuloTempo($medio) : '—',
                'abertos' => BacklogItem::query()->whereNull('concluido_em')->count(),
            ],
            'serie' => $serie,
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

    private function quandoLocal(BacklogItem $item): ?Carbon
    {
        if ($item->concluido_em === null) {
            return null;
        }

        return Carbon::parse($item->concluido_em)->timezone(self::FUSO);
    }
}
