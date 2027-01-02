<?php

namespace App\Services\Consulta;

use App\Models\FiscalCest;
use App\Models\FiscalNcm;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;

class FiscalCatalogService
{
    /**
     * @return list<array{codigo: string, descricao: string, fonte: string, destaque: bool}>
     */
    public function searchNcm(?string $query, int $limit = 20): array
    {
        $q = $this->normalizeQuery($query);
        $limit = max(1, min($limit, 40));

        $local = $this->searchLocalNcm($q, $limit);

        if ($q === '' || count($local) >= 8 || strlen($q) < 3) {
            return array_slice($local, 0, $limit);
        }

        try {
            $remote = $this->searchBrasilApiNcm($q, $limit);
        } catch (\Throwable) {
            $remote = [];
        }

        return array_slice($this->mergeByCodigo($local, $remote), 0, $limit);
    }

    /**
     * @return list<array{codigo: string, descricao: string, fonte: string, segmento: ?string, observacao: ?string, vinculado_ncm: bool, meta?: string}>
     */
    public function searchCest(?string $query, ?string $ncm = null, int $limit = 20): array
    {
        $q = $this->normalizeQuery($query);
        $ncmDigits = preg_replace('/\D/', '', $ncm ?? '') ?? '';
        $limit = max(1, min($limit, 40));

        if (strlen($ncmDigits) >= 4) {
            $linked = FiscalCest::query()
                ->where('ativo', true)
                ->whereHas('ncms', function ($query) use ($ncmDigits) {
                    $query->where('codigo', 'like', $ncmDigits.'%');
                })
                ->orderBy('codigo')
                ->limit($limit)
                ->get();

            if ($linked->isNotEmpty() && ($q === '' || $this->matchesAnyCest($linked, $q))) {
                $items = $linked
                    ->filter(fn (FiscalCest $c) => $q === '' || $this->matchText($c->codigo.' '.$c->descricao, $q))
                    ->take($limit)
                    ->map(fn (FiscalCest $c) => $this->formatCest($c, true))
                    ->values()
                    ->all();

                if ($items !== []) {
                    array_unshift($items, $this->emptyCestOption());

                    return array_slice($items, 0, $limit + 1);
                }
            }
        }

        $builder = FiscalCest::query()->where('ativo', true);
        if ($q !== '') {
            $builder->where(function ($query) use ($q) {
                $digits = preg_replace('/\D/', '', $q) ?? '';
                $query->where('codigo', 'like', $digits.'%')
                    ->orWhere('descricao', 'like', '%'.$q.'%');
            });
        }

        $items = $builder->orderBy('codigo')->limit($limit)->get()
            ->map(fn (FiscalCest $c) => $this->formatCest($c, false))
            ->all();

        if ($q === '' || str_contains(mb_strtolower($q), 'sem') || str_contains(mb_strtolower($q), 'vazio') || $q === '0') {
            array_unshift($items, $this->emptyCestOption());
        }

        return array_slice($items, 0, $limit + 1);
    }

    /** @return list<array<string, mixed>> */
    public function searchCsosn(?string $query, int $limit = 20): array
    {
        return $this->filterStatic(FiscalCatalogData::csosn(), $query, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function searchCfop(?string $query, ?string $tipo = null, int $limit = 20): array
    {
        $tipoNorm = $tipo !== null ? mb_strtoupper(trim($tipo)) : null;
        $items = FiscalCatalogData::cfops();

        if ($tipoNorm === 'ENTRADA' || $tipoNorm === 'SAIDA') {
            $items = array_values(array_filter(
                $items,
                fn (array $row) => ($row['tipo'] ?? '') === $tipoNorm
            ));
        }

        return $this->filterStatic($items, $query, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function searchCstIcms(?string $query, int $limit = 20): array
    {
        return $this->filterStatic(FiscalCatalogData::cstIcms(), $query, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function searchCstPisCofins(?string $query, int $limit = 20): array
    {
        return $this->filterStatic(FiscalCatalogData::cstPisCofins(), $query, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function searchCstCbs(?string $query, int $limit = 20): array
    {
        return $this->filterStatic(FiscalCatalogData::cstCbs(), $query, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function searchCClassTrib(?string $query, int $limit = 20, ?string $cst = null, ?bool $somenteNfe = null): array
    {
        $items = FiscalCatalogData::cClassTrib();
        $cstDigits = preg_replace('/\D/', '', (string) $cst) ?: '';
        if (strlen($cstDigits) === 3) {
            $items = array_values(array_filter(
                $items,
                fn (array $row) => ($row['cst'] ?? '') === $cstDigits
            ));
        }
        if ($somenteNfe === true) {
            $items = array_values(array_filter(
                $items,
                fn (array $row) => (bool) ($row['ind_nfe'] ?? false)
            ));
        }

        usort($items, function (array $a, array $b) {
            return [
                (int) ($b['destaque'] ?? false),
                (int) ($b['ind_nfe'] ?? false),
                $a['codigo'] ?? '',
            ] <=> [
                (int) ($a['destaque'] ?? false),
                (int) ($a['ind_nfe'] ?? false),
                $b['codigo'] ?? '',
            ];
        });

        return $this->filterStatic($items, $query, $limit, preservarOrdem: true);
    }

    /** @return list<array<string, mixed>> */
    public function searchCstIpi(?string $query, int $limit = 20, ?string $tipo = null, ?string $modo = null): array
    {
        $items = FiscalCatalogData::cstIpi();
        $tipoNorm = $tipo !== null ? mb_strtoupper(trim($tipo)) : null;
        if ($tipoNorm === 'ENTRADA' || $tipoNorm === 'SAIDA') {
            $items = array_values(array_filter(
                $items,
                fn (array $row) => ($row['tipo'] ?? '') === $tipoNorm
            ));
        }
        $modoNorm = $modo !== null ? mb_strtolower(trim($modo)) : null;
        if (in_array($modoNorm, ['tributado', 'nao_tributado'], true)) {
            $items = array_values(array_filter(
                $items,
                fn (array $row) => ($row['modo'] ?? '') === $modoNorm
            ));
        }

        return $this->filterStatic($items, $query, $limit);
    }

    /** @return list<array<string, mixed>> */
    public function searchCEnqIpi(?string $query, int $limit = 20, ?string $cstIpi = null): array
    {
        $items = FiscalCatalogData::cEnqIpi();
        $cst = str_pad(substr(preg_replace('/\D/', '', (string) $cstIpi) ?: '', 0, 2), 2, '0', STR_PAD_LEFT);
        $faixa = match ($cst) {
            '02', '52' => '301-399',
            '04', '54' => '001-099',
            '05', '55' => '101-199',
            default => null,
        };
        if ($faixa !== null && strlen(preg_replace('/\D/', '', (string) $cstIpi) ?: '') === 2) {
            $items = array_values(array_filter(
                $items,
                fn (array $row) => ($row['faixa'] ?? '') === $faixa
            ));
        }

        return $this->filterStatic($items, $query, $limit);
    }

    /** @return list<array{codigo: string, descricao: string}> */
    public function origens(): array
    {
        return FiscalCatalogData::origens();
    }

    public function seedCatalog(): void
    {
        foreach (FiscalCatalogData::ncms() as $row) {
            FiscalNcm::query()->updateOrCreate(
                ['codigo' => $row['codigo']],
                [
                    'descricao' => $row['descricao'],
                    'destaque' => $row['destaque'],
                    'ativo' => true,
                ]
            );
        }

        foreach (FiscalCatalogData::cests() as $row) {
            FiscalCest::query()->updateOrCreate(
                ['codigo' => $row['codigo']],
                [
                    'descricao' => $row['descricao'],
                    'segmento' => $row['segmento'],
                    'observacao' => $row['observacao'],
                    'ativo' => true,
                ]
            );

            foreach ($row['ncms'] ?? [] as $ncmCodigo) {
                if (! FiscalNcm::query()->where('codigo', $ncmCodigo)->exists()) {
                    continue;
                }
                DB::table('fiscal_ncm_cest')->updateOrInsert(
                    ['ncm_codigo' => $ncmCodigo, 'cest_codigo' => $row['codigo']],
                    ['updated_at' => now(), 'created_at' => now()]
                );
            }
        }
    }

    /**
     * @return list<array{codigo: string, descricao: string, fonte: string, destaque: bool}>
     */
    private function searchLocalNcm(string $q, int $limit): array
    {
        $builder = FiscalNcm::query()->where('ativo', true);

        if ($q === '') {
            $builder->orderByDesc('destaque')->orderBy('codigo');
        } else {
            $digits = preg_replace('/\D/', '', $q) ?? '';
            $builder->where(function ($query) use ($q, $digits) {
                if ($digits !== '') {
                    $query->where('codigo', 'like', $digits.'%');
                }
                $query->orWhere('descricao', 'like', '%'.$q.'%');
            })
                ->orderByDesc('destaque')
                ->orderByRaw('CASE WHEN codigo LIKE ? THEN 0 ELSE 1 END', [$digits.'%'])
                ->orderBy('codigo');
        }

        return $builder->limit($limit)->get()->map(fn (FiscalNcm $n) => [
            'codigo' => $n->codigo,
            'descricao' => $n->descricao,
            'fonte' => 'local',
            'destaque' => (bool) $n->destaque,
        ])->all();
    }

    /**
     * @return list<array{codigo: string, descricao: string, fonte: string, destaque: bool}>
     */
    private function searchBrasilApiNcm(string $q, int $limit): array
    {
        $cacheKey = 'fiscal:ncm:'.md5(mb_strtolower($q));
        /** @var list<array{codigo: string, descricao: string, fonte: string, destaque: bool}>|null $cached */
        $cached = Cache::get($cacheKey);
        if (is_array($cached)) {
            return array_slice($cached, 0, $limit);
        }

        $base = rtrim((string) config('literp.brasilapi_base', 'https://brasilapi.com.br/api'), '/');
        $response = Http::timeout(8)
            ->acceptJson()
            ->get("{$base}/ncm/v1", ['search' => $q]);

        if ($response->failed()) {
            return [];
        }

        $payload = is_array($response->json()) ? $response->json() : [];
        $items = [];
        foreach ($payload as $row) {
            if (! is_array($row)) {
                continue;
            }
            $codigo = preg_replace('/\D/', '', (string) ($row['codigo'] ?? '')) ?? '';
            $descricao = trim((string) ($row['descricao'] ?? ''));
            if (strlen($codigo) !== 8 || $descricao === '') {
                continue;
            }
            $items[] = [
                'codigo' => $codigo,
                'descricao' => $descricao,
                'fonte' => 'brasilapi',
                'destaque' => false,
            ];
        }

        Cache::put($cacheKey, $items, now()->addDays(14));

        return array_slice($items, 0, $limit);
    }

    /**
     * @param  list<array{codigo: string, descricao: string, fonte: string, destaque?: bool}>  $primary
     * @param  list<array{codigo: string, descricao: string, fonte: string, destaque?: bool}>  $secondary
     * @return list<array{codigo: string, descricao: string, fonte: string, destaque: bool}>
     */
    private function mergeByCodigo(array $primary, array $secondary): array
    {
        $seen = [];
        $out = [];
        foreach (array_merge($primary, $secondary) as $row) {
            $codigo = $row['codigo'];
            if (isset($seen[$codigo])) {
                continue;
            }
            $seen[$codigo] = true;
            $out[] = [
                'codigo' => $codigo,
                'descricao' => $row['descricao'],
                'fonte' => $row['fonte'],
                'destaque' => (bool) ($row['destaque'] ?? false),
            ];
        }

        return $out;
    }

    /**
     * @param  list<array<string, mixed>>  $items
     * @return list<array<string, mixed>>
     */
    private function filterStatic(array $items, ?string $query, int $limit, bool $preservarOrdem = false): array
    {
        $q = $this->normalizeQuery($query);
        $limit = max(1, min($limit, 40));

        if ($q !== '') {
            $items = array_values(array_filter(
                $items,
                fn (array $row) => $this->matchText(
                    ($row['codigo'] ?? '').' '.($row['descricao'] ?? '').' '.($row['observacao'] ?? ''),
                    $q
                )
            ));
        } elseif (! $preservarOrdem) {
            usort($items, function (array $a, array $b) {
                $da = (int) ($a['destaque'] ?? false);
                $db = (int) ($b['destaque'] ?? false);

                return [$db, $a['codigo'] ?? ''] <=> [$da, $b['codigo'] ?? ''];
            });
        }

        return array_slice(array_map(function (array $row) {
            $row['destaque'] = (bool) ($row['destaque'] ?? false);

            return $row;
        }, $items), 0, $limit);
    }

    /** @return array{codigo: string, descricao: string, fonte: string, segmento: ?string, observacao: ?string, vinculado_ncm: bool, meta: ?string} */
    private function formatCest(FiscalCest $cest, bool $vinculado): array
    {
        return [
            'codigo' => $cest->codigo,
            'descricao' => $cest->descricao,
            'fonte' => 'local',
            'segmento' => $cest->segmento,
            'observacao' => $cest->observacao,
            'vinculado_ncm' => $vinculado,
            'meta' => $vinculado ? 'Vinculado ao NCM' : null,
        ];
    }

    /** @return array{codigo: string, descricao: string, fonte: string, segmento: null, observacao: string, vinculado_ncm: bool, meta: null} */
    private function emptyCestOption(): array
    {
        return [
            'codigo' => '',
            'descricao' => 'Sem CEST (não enquadrado em ST)',
            'fonte' => 'local',
            'segmento' => null,
            'observacao' => 'Sem CEST — não sujeito a ICMS-ST / finalidade não enquadrada.',
            'vinculado_ncm' => false,
            'meta' => null,
        ];
    }

    /** @param  \Illuminate\Support\Collection<int, FiscalCest>  $rows */
    private function matchesAnyCest($rows, string $q): bool
    {
        foreach ($rows as $row) {
            if ($this->matchText($row->codigo.' '.$row->descricao, $q)) {
                return true;
            }
        }

        return false;
    }

    private function matchText(string $haystack, string $needle): bool
    {
        $h = mb_strtolower($haystack);
        $n = mb_strtolower($needle);
        $hDigits = preg_replace('/\D/', '', $h) ?? '';
        $nDigits = preg_replace('/\D/', '', $n) ?? '';

        if ($nDigits !== '' && str_starts_with($hDigits, $nDigits)) {
            return true;
        }

        return str_contains($h, $n);
    }

    private function normalizeQuery(?string $query): string
    {
        return trim((string) $query);
    }
}
