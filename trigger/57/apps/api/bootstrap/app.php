<?php

use App\Services\Auth\SessaoAcessoService;
use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withSchedule(function (\Illuminate\Console\Scheduling\Schedule $schedule): void {
        // Homolog/prod: delta diário. Em local o job/adaptador não chama SEFAZ.
        $schedule->command('dfe:sync --modo=delta --queue')
            ->dailyAt('06:15')
            ->withoutOverlapping(10);

        // ADR-021: renovação mensal — abre fatura na janela de alerta (não só no login).
        $schedule->command('licenca:garantir-cobranca')
            ->dailyAt('06:30')
            ->withoutOverlapping(30);
    })
    ->withMiddleware(function (Middleware $middleware): void {
        // App só recebe tráfego via nginx/Caddy (Docker/Lightsail/Tunnel).
        // '*' fazia $request->ip() = gateway e o throttle virar balde global (padrão 43).
        $middleware->trustProxies(
            at: ['127.0.0.1', '::1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16'],
            headers: Request::HEADER_X_FORWARDED_FOR
                | Request::HEADER_X_FORWARDED_HOST
                | Request::HEADER_X_FORWARDED_PORT
                | Request::HEADER_X_FORWARDED_PROTO
                | Request::HEADER_X_FORWARDED_PREFIX
        );
        $middleware->api(prepend: [
            \App\Http\Middleware\AssignCorrelationId::class,
            \App\Http\Middleware\EnsureFirstPartyOrigin::class,
        ]);
        $middleware->statefulApi();
        // Webhooks bancários (Inter) não têm cookie/CSRF — mesmo padrão ASAAS/Inter do 43.
        $middleware->validateCsrfTokens(except: [
            'api/v1/webhooks/*',
        ]);
        $middleware->alias([
            'perm' => \App\Http\Middleware\EnsurePermission::class,
            'sessao' => \App\Http\Middleware\EnsureSessaoAcesso::class,
            'licenca' => \App\Http\Middleware\EnsureLicencaAcesso::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            $codigo = $request->attributes->get(
                'auth_sessao_codigo',
                SessaoAcessoService::CODIGO_NAO_AUTENTICADO,
            );

            $mensagens = [
                SessaoAcessoService::CODIGO_SESSAO_INATIVA => 'Sessão encerrada por inatividade. Entre novamente.',
                SessaoAcessoService::CODIGO_SESSAO_SUBSTITUIDA => 'Sessão encerrada: este usuário entrou em outro lugar.',
                SessaoAcessoService::CODIGO_NAO_AUTENTICADO => 'Sessão encerrada. Entre novamente.',
            ];

            return response()->json([
                'message' => $mensagens[$codigo] ?? $e->getMessage() ?: 'Não autenticado.',
                'code' => $codigo,
                'correlation_id' => $request->attributes->get('correlation_id'),
            ], 401);
        });

        $exceptions->render(function (\Symfony\Component\HttpKernel\Exception\HttpException $e, Request $request) {
            if ($e->getStatusCode() !== 403) {
                return null;
            }
            if (! $request->is('api/*') && ! $request->expectsJson()) {
                return null;
            }

            return response()->json([
                'message' => $e->getMessage() !== '' ? $e->getMessage() : 'Sem permissão.',
                'code' => 'FORBIDDEN',
                'correlation_id' => $request->attributes->get('correlation_id'),
            ], 403);
        });
    })->create();
