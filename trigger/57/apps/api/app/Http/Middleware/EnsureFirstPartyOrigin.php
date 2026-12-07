<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SPA same-origin (nginx → /api) às vezes não envia Origin/Referer em GET.
 * Sem isso o Sanctum não inicia sessão e o login “some” no refresh.
 *
 * NÃO inventar Origin em health / público / webhooks — evita sessão anônima
 * no Redis (flood → LRU/noeviction pressão) e CSRF stateful indevido.
 */
final class EnsureFirstPartyOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($this->isAnonymousSurface($request)) {
            return $next($request);
        }

        if (! $request->headers->has('Origin') && ! $request->headers->has('Referer')) {
            // Preferir o Host real (ex.: sandliterp.triggerti.com via tunnel).
            $host = $request->getHost();
            if ($host !== '') {
                $scheme = $request->isSecure() ? 'https' : 'http';
                $request->headers->set('Origin', $scheme.'://'.$host);
            } else {
                $appUrl = rtrim((string) config('app.url'), '/');
                if ($appUrl !== '') {
                    $request->headers->set('Origin', $appUrl);
                }
            }
        }

        return $next($request);
    }

    private function isAnonymousSurface(Request $request): bool
    {
        return $request->is(
            'api/v1/health',
            'api/v1/webhooks/*',
            'api/v1/public/*',
            'up',
            'health',
        );
    }
}
