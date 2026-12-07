<?php

namespace App\Http\Middleware;

use App\Services\Licenca\LicencaAcessoService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Bloqueia APIs do ERP quando mensalidade vencida (ADR-021).
 * Libera auth, licença (quitação) e rotas plataforma.*.
 */
class EnsureLicencaAcesso
{
    public function __construct(private readonly LicencaAcessoService $licenca) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null || ! $this->licenca->enforceAtivo()) {
            return $next($request);
        }

        if ($user->isPlataforma()) {
            return $next($request);
        }

        $path = '/'.$request->path();
        if ($this->rotaLiberada($path)) {
            return $next($request);
        }

        if (! $this->licenca->bloqueado($user)) {
            return $next($request);
        }

        $snap = $this->licenca->snapshot($user);

        return response()->json([
            'message' => $snap['mensagem'] ?? 'Mensalidade vencida. Quite para continuar.',
            'code' => 'LICENCA_BLOQUEADA',
            'licenca' => $snap,
        ], 402);
    }

    private function rotaLiberada(string $path): bool
    {
        $liberadas = [
            '/api/v1/auth/',
            '/api/v1/licenca/',
            '/api/v1/plataforma/',
            '/api/v1/health',
        ];
        foreach ($liberadas as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return true;
            }
        }

        return false;
    }
}
