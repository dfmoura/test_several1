<?php

namespace App\Http\Middleware;

use App\Services\Auth\SessaoAcessoService;
use Closure;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

/**
 * Garante que a sessão cookie autenticada ainda é o claim vivo do usuário.
 */
class EnsureSessaoAcesso
{
    public function __construct(
        private readonly SessaoAcessoService $sessaoAcesso,
    ) {}

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user === null) {
            return $next($request);
        }

        $sessaoId = $request->session()->getId();
        if ($this->sessaoAcesso->garantirSessaoViva($user, $sessaoId)) {
            return $next($request);
        }

        Auth::guard('web')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        throw new AuthenticationException('Sessão encerrada. Entre novamente.');
    }
}
