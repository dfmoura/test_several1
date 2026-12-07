<?php

namespace App\Support;

use Illuminate\Http\Request;

/**
 * Paginação canônica da API (docs/09) — page/per_page com teto seguro.
 */
final class Paginacao
{
    /**
     * @return array{page: int, per_page: int}
     */
    public static function fromRequest(Request $request, int $defaultPerPage = 50, int $maxPerPage = 100): array
    {
        $page = max(1, (int) $request->query('page', 1));
        $per = (int) $request->query('per_page', $defaultPerPage);
        if ($per < 1) {
            $per = $defaultPerPage;
        }
        $per = min($maxPerPage, $per);

        return ['page' => $page, 'per_page' => $per];
    }

    /**
     * @param  \Illuminate\Contracts\Pagination\LengthAwarePaginator<int, mixed>  $paginator
     * @return array{page: int, per_page: int, total: int, last_page: int}
     */
    public static function meta($paginator): array
    {
        return [
            'page' => $paginator->currentPage(),
            'per_page' => $paginator->perPage(),
            'total' => $paginator->total(),
            'last_page' => $paginator->lastPage(),
        ];
    }
}
