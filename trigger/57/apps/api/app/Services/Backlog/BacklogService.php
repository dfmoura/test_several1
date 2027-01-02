<?php

namespace App\Services\Backlog;

use App\Models\BacklogItem;
use App\Services\Auditoria\AuditoriaService;
use App\Support\CodigoSequencia;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Registro e consulta do backlog (ADR-031).
 * Escrita só pelos comandos Artisan; a API HTTP é somente leitura.
 * Tempo de realização desconta o intervalo de sono 23:10–05:30 (America/Sao_Paulo).
 */
final class BacklogService
{
    public const FUSO = 'America/Sao_Paulo';

    public const SONO_INICIO = '23:10:00';

    public const SONO_FIM = '05:30:00';

    public function __construct(private readonly AuditoriaService $auditoria) {}

    /**
     * @return list<array<string, mixed>>
     */
    public function listar(?string $q = null, ?string $situacao = null): array
    {
        $query = BacklogItem::query()
            ->orderByRaw('concluido_em IS NULL DESC')
            ->orderByDesc('iniciado_em')
            ->orderByDesc('id');

        if ($situacao === 'abertos') {
            $query->whereNull('concluido_em');
        } elseif ($situacao === 'concluidos') {
            $query->whereNotNull('concluido_em');
        }

        $termo = trim((string) $q);
        if ($termo !== '') {
            $like = '%'.$termo.'%';
            $query->where(function ($inner) use ($like) {
                $inner->where('codigo', 'like', $like)
                    ->orWhere('demanda', 'like', $like)
                    ->orWhere('observacao_conclusao', 'like', $like);
            });
        }

        return $query->get()->map(fn (BacklogItem $item) => $this->toOut($item))->all();
    }

    /**
     * @return array<string, mixed>
     */
    public function registrar(string $demanda): array
    {
        $texto = $this->normalizarDemanda($demanda);

        $item = DB::transaction(function () use ($texto) {
            $codigo = CodigoSequencia::next(
                'backlog',
                'BLG-',
                5,
                fn () => CodigoSequencia::maxSufixo('backlog_itens'),
            );

            return BacklogItem::query()->create([
                'codigo' => $codigo,
                'demanda' => $texto,
                'iniciado_em' => now(),
                'concluido_em' => null,
                'observacao_conclusao' => null,
            ]);
        });

        $out = $this->toOut($item);
        $this->auditoria->registrar(
            'backlog.registrar',
            null,
            'backlog_item',
            $item->id,
            null,
            $out,
            ['origem' => 'artisan', 'codigo' => $item->codigo],
        );

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function concluir(string $codigo, string $observacao): array
    {
        $chave = strtoupper(trim($codigo));
        if ($chave === '') {
            throw ValidationException::withMessages([
                'codigo' => ['Informe o código da demanda (BLG-).'],
            ]);
        }

        $textoObs = $this->normalizarObservacao($observacao);

        $item = BacklogItem::query()->where('codigo', $chave)->first();
        if ($item === null) {
            throw ValidationException::withMessages([
                'codigo' => ['Demanda não encontrada: '.$chave],
            ]);
        }
        if ($item->isConcluido()) {
            throw ValidationException::withMessages([
                'codigo' => ['A demanda '.$chave.' já está concluída.'],
            ]);
        }

        $antes = $this->toOut($item);
        $item->concluido_em = now();
        $item->observacao_conclusao = $textoObs;
        $item->save();

        $out = $this->toOut($item->fresh());
        $this->auditoria->registrar(
            'backlog.concluir',
            null,
            'backlog_item',
            $item->id,
            $antes,
            $out,
            ['origem' => 'artisan', 'codigo' => $item->codigo],
        );

        return $out;
    }

    /**
     * Lança demanda histórica já concluída, com início/fim reais.
     * Idempotente por demanda + iniciado_em.
     *
     * @return array{item: array<string, mixed>, criado: bool}
     */
    public function lancarHistorico(string $demanda, string $inicio, string $fim, string $observacao): array
    {
        $texto = $this->normalizarDemanda($demanda);
        $textoObs = $this->normalizarObservacao($observacao);
        $iniciado = $this->parseLocal($inicio, 'inicio');
        $concluido = $this->parseLocal($fim, 'fim');

        if ($concluido->lt($iniciado)) {
            throw ValidationException::withMessages([
                'fim' => ['O fim não pode ser anterior ao início.'],
            ]);
        }

        $existente = BacklogItem::query()
            ->where('demanda', $texto)
            ->where('iniciado_em', $iniciado->copy()->utc()->format('Y-m-d H:i:s'))
            ->first();
        if ($existente !== null) {
            return ['item' => $this->toOut($existente), 'criado' => false];
        }

        $item = DB::transaction(function () use ($texto, $textoObs, $iniciado, $concluido) {
            $codigo = CodigoSequencia::next(
                'backlog',
                'BLG-',
                5,
                fn () => CodigoSequencia::maxSufixo('backlog_itens'),
            );

            return BacklogItem::query()->create([
                'codigo' => $codigo,
                'demanda' => $texto,
                'iniciado_em' => $iniciado->copy()->utc(),
                'concluido_em' => $concluido->copy()->utc(),
                'observacao_conclusao' => $textoObs,
            ]);
        });

        $out = $this->toOut($item);
        $this->auditoria->registrar(
            'backlog.registrar',
            null,
            'backlog_item',
            $item->id,
            null,
            $out,
            ['origem' => 'artisan-historico', 'codigo' => $item->codigo],
        );

        return ['item' => $out, 'criado' => true];
    }

    /**
     * Corrige demanda, janela e observação de um lançamento histórico já concluído.
     *
     * @return array<string, mixed>
     */
    public function corrigirHistorico(string $codigo, string $demanda, string $inicio, string $fim, string $observacao): array
    {
        $chave = strtoupper(trim($codigo));
        if ($chave === '') {
            throw ValidationException::withMessages([
                'codigo' => ['Informe o código da demanda (BLG-).'],
            ]);
        }

        $texto = $this->normalizarDemanda($demanda);
        $textoObs = $this->normalizarObservacao($observacao);
        $iniciado = $this->parseLocal($inicio, 'inicio');
        $concluido = $this->parseLocal($fim, 'fim');

        if ($concluido->lt($iniciado)) {
            throw ValidationException::withMessages([
                'fim' => ['O fim não pode ser anterior ao início.'],
            ]);
        }

        $item = BacklogItem::query()->where('codigo', $chave)->first();
        if ($item === null) {
            throw ValidationException::withMessages([
                'codigo' => ['Demanda não encontrada: '.$chave],
            ]);
        }
        if (! $item->isConcluido()) {
            throw ValidationException::withMessages([
                'codigo' => ['Só é possível corrigir demanda já concluída: '.$chave],
            ]);
        }

        $antes = $this->toOut($item);
        $item->demanda = $texto;
        $item->iniciado_em = $iniciado->copy()->utc();
        $item->concluido_em = $concluido->copy()->utc();
        $item->observacao_conclusao = $textoObs;
        $item->save();

        $out = $this->toOut($item->fresh());
        $this->auditoria->registrar(
            'backlog.corrigir-historico',
            null,
            'backlog_item',
            $item->id,
            $antes,
            $out,
            ['origem' => 'artisan-historico', 'codigo' => $item->codigo],
        );

        return $out;
    }

    /**
     * @return array<string, mixed>
     */
    public function toOut(BacklogItem $item): array
    {
        $segundos = $this->tempoSegundos($item);

        return [
            'id' => $item->id,
            'codigo' => $item->codigo,
            'demanda' => $item->demanda,
            'situacao' => $item->isConcluido() ? 'CONCLUIDO' : 'ABERTO',
            'iniciado_em' => optional($item->iniciado_em)?->toIso8601String(),
            'concluido_em' => optional($item->concluido_em)?->toIso8601String(),
            'observacao_conclusao' => $item->observacao_conclusao,
            'tempo_segundos' => $segundos,
            'tempo_rotulo' => $segundos === null ? null : self::rotuloTempo($segundos),
        ];
    }

    public function tempoSegundos(BacklogItem $item): ?int
    {
        if ($item->iniciado_em === null || $item->concluido_em === null) {
            return null;
        }

        return self::segundosUteis($item->iniciado_em, $item->concluido_em);
    }

    /**
     * Segundos entre início e fim, sem contar 23:10–05:30 em America/Sao_Paulo.
     */
    public static function segundosUteis(\DateTimeInterface $inicio, \DateTimeInterface $fim): int
    {
        $de = Carbon::parse($inicio)->timezone(self::FUSO);
        $ate = Carbon::parse($fim)->timezone(self::FUSO);
        if ($ate->lte($de)) {
            return 0;
        }

        $total = 0;
        $cursor = $de->copy();

        while ($cursor->lt($ate)) {
            $dia = $cursor->copy()->startOfDay();
            $acorda = $dia->copy()->setTime(5, 30, 0);
            $dorme = $dia->copy()->setTime(23, 10, 0);

            if ($cursor->lt($acorda)) {
                $cursor = $acorda->copy();
                continue;
            }
            if ($cursor->gte($dorme)) {
                $cursor = $dia->copy()->addDay()->setTime(5, 30, 0);
                continue;
            }

            $trechoFim = $ate->lt($dorme) ? $ate->copy() : $dorme->copy();
            if ($trechoFim->gt($cursor)) {
                $total += (int) $cursor->diffInSeconds($trechoFim);
            }
            $cursor = $trechoFim->equalTo($dorme)
                ? $dia->copy()->addDay()->setTime(5, 30, 0)
                : $ate->copy();
        }

        return max(0, $total);
    }

    public static function rotuloTempo(int $segundos): string
    {
        $segundos = max(0, $segundos);
        if ($segundos < 60) {
            return $segundos.' s';
        }

        $minutos = intdiv($segundos, 60);
        if ($minutos < 60) {
            return $minutos.' min';
        }

        $horas = intdiv($minutos, 60);
        $min = $minutos % 60;
        if ($horas < 24) {
            return $min > 0 ? $horas.' h '.$min.' min' : $horas.' h';
        }

        $dias = intdiv($horas, 24);
        $hr = $horas % 24;

        return $hr > 0 ? $dias.' d '.$hr.' h' : $dias.' d';
    }

    private function normalizarDemanda(string $demanda): string
    {
        $texto = trim($demanda);
        if ($texto === '') {
            throw ValidationException::withMessages([
                'demanda' => ['Informe a demanda.'],
            ]);
        }
        if (mb_strlen($texto) > 500) {
            throw ValidationException::withMessages([
                'demanda' => ['A demanda pode ter no máximo 500 caracteres.'],
            ]);
        }

        return $texto;
    }

    private function normalizarObservacao(string $observacao): string
    {
        $texto = trim($observacao);
        if ($texto === '') {
            throw ValidationException::withMessages([
                'observacao' => ['Informe a observação da conclusão.'],
            ]);
        }
        if (mb_strlen($texto) > 500) {
            throw ValidationException::withMessages([
                'observacao' => ['A observação pode ter no máximo 500 caracteres.'],
            ]);
        }

        return $texto;
    }

    private function parseLocal(string $valor, string $campo): Carbon
    {
        $texto = trim($valor);
        if ($texto === '') {
            throw ValidationException::withMessages([
                $campo => ['Informe a data/hora de '.$campo.'.'],
            ]);
        }

        try {
            return Carbon::parse($texto, self::FUSO);
        } catch (\Throwable) {
            throw ValidationException::withMessages([
                $campo => ['Data/hora inválida em '.$campo.'.'],
            ]);
        }
    }
}
