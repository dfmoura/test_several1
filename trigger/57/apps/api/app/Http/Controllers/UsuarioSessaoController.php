<?php

namespace App\Http\Controllers;

use App\Models\User;
use App\Services\Auditoria\AuditoriaService;
use App\Services\Auth\SessaoAcessoService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/**
 * Liberação administrativa de sessão órfã (sem módulo Usuários completo ainda).
 */
class UsuarioSessaoController extends Controller
{
    public function __construct(
        private readonly SessaoAcessoService $sessaoAcesso,
        private readonly AuditoriaService $auditoria,
    ) {}

    /** Lista assentos vivos (P2-05) — só admin/usuarios.gerir. */
    public function index(): JsonResponse
    {
        $limite = now()->subMinutes($this->sessaoAcesso->idleMinutes());
        $users = User::query()
            ->with('role:id,codigo,nome')
            ->whereNotNull('sessao_id')
            ->where('sessao_visto_em', '>=', $limite)
            ->orderByDesc('sessao_visto_em')
            ->get(['id', 'name', 'email', 'role_id', 'sessao_visto_em']);

        return response()->json([
            'politica' => [
                'idle_minutes' => $this->sessaoAcesso->idleMinutes(),
                'max_usuarios_simultaneos' => $this->sessaoAcesso->maxUsuariosSimultaneos(),
                'ocupados' => $users->count(),
            ],
            'sessoes' => $users->map(fn (User $u) => [
                'id' => $u->id,
                'name' => $u->name,
                'email' => $u->email,
                'role' => $u->role?->codigo,
                'visto_em' => $u->sessao_visto_em?->toIso8601String(),
            ])->values(),
        ]);
    }

    public function liberar(Request $request, int $id): JsonResponse
    {
        $alvo = User::query()->findOrFail($id);

        $this->sessaoAcesso->encerrarSessoes($alvo);

        $this->auditoria->registrar(
            'auth.sessao_liberada',
            $request->user(),
            alvoTipo: 'user',
            alvoId: $alvo->id,
            meta: ['email' => $alvo->email],
            request: $request,
        );

        return response()->json(['ok' => true]);
    }
}
