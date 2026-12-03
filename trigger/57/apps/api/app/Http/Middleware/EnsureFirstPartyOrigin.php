<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * SPA same-origin (nginx → /api) às vezes não envia Origin/Referer em GET.
 * Sem isso o Sanctum não inicia sessão e o login “some” no refresh.
 */
final class EnsureFirstPartyOrigin
{
    public function handle(Request $request, Closure $next): Response
    {
        if (! $request->headers->has('Origin') && ! $request->headers->has('Referer')) {
            $appUrl = rtrim((string) config('app.url'), '/');
            if ($appUrl !== '') {
                $request->headers->set('Origin', $appUrl);
            }
        }

        return $next($request);
    }
}
