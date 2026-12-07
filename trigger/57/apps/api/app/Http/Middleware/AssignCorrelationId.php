<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;

/**
 * Correlation id por request (docs/02) — propaga X-Request-Id e log context.
 */
final class AssignCorrelationId
{
    public const HEADER = 'X-Request-Id';

    public function handle(Request $request, Closure $next): Response
    {
        $incoming = trim((string) $request->headers->get(self::HEADER, ''));
        $id = $incoming !== '' && strlen($incoming) <= 64
            ? $incoming
            : (string) Str::uuid();

        $request->headers->set(self::HEADER, $id);
        $request->attributes->set('correlation_id', $id);

        Log::shareContext(['correlation_id' => $id]);

        /** @var Response $response */
        $response = $next($request);
        $response->headers->set(self::HEADER, $id);

        return $response;
    }
}
