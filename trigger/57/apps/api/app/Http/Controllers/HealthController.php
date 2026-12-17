<?php

namespace App\Http\Controllers;

use App\Services\Mail\MailInstalacaoDiagnostico;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Throwable;

class HealthController extends Controller
{
    public function __invoke(MailInstalacaoDiagnostico $mailDiag): JsonResponse
    {
        $checks = [
            'api' => 'ok',
            'database' => $this->checkDatabase(),
            'redis' => $this->checkRedis(),
        ];

        $ok = ! in_array('error', $checks, true);

        return response()->json([
            'status' => $ok ? 'ok' : 'degraded',
            'product' => 'LITERP',
            'stage' => config('literp.stage', env('ERP_STAGE', 'local')),
            'checks' => $checks,
            // ADR-022: informativo — NÃO entra em checks/liveness (lab pode ser log).
            'mail' => $mailDiag->snapshot(),
            'time' => now()->toIso8601String(),
        ], $ok ? 200 : 503);
    }

    private function checkDatabase(): string
    {
        try {
            DB::connection()->getPdo();
            DB::select('select 1');

            return 'ok';
        } catch (Throwable) {
            return 'error';
        }
    }

    private function checkRedis(): string
    {
        try {
            Redis::connection()->ping();

            return 'ok';
        } catch (Throwable) {
            return 'error';
        }
    }
}
