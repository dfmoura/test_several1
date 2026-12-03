<?php

namespace App\Http\Controllers;

use App\Models\AuditoriaEvento;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AuditoriaController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $limit = min(200, max(1, (int) $request->query('limit', 50)));

        $list = AuditoriaEvento::query()
            ->orderByDesc('id')
            ->limit($limit)
            ->get()
            ->map(fn (AuditoriaEvento $e) => [
                'id' => $e->id,
                'acao' => $e->acao,
                'actor_id' => $e->actor_id,
                'actor_email' => $e->actor_email,
                'ip' => $e->ip,
                'alvo_tipo' => $e->alvo_tipo,
                'alvo_id' => $e->alvo_id,
                'before' => $e->before,
                'after' => $e->after,
                'meta' => $e->meta,
                'created_at' => $e->created_at?->toIso8601String(),
            ]);

        return response()->json(['eventos' => $list]);
    }
}
