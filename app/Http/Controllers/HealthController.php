<?php

namespace App\Http\Controllers;

use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class HealthController extends Controller
{
    /**
     * Stateless readiness/liveness probe verifying database connectivity and latency.
     */
    public function __invoke(): JsonResponse
    {
        $startedAt = hrtime(true);
        $dbOk = false;

        try {
            DB::select('SELECT 1');
            $dbOk = true;
        } catch (Throwable $e) {
            try {
                Log::channel('attendance_json')->error('healthcheck.database_failed', [
                    'event' => 'healthcheck.database_failed',
                    'connection' => config('database.default'),
                    'exception' => $e::class,
                ]);
            } catch (Throwable) {
                // Never mask a 503 health response if logging itself cannot write.
            }
        }

        $latencyMs = round((hrtime(true) - $startedAt) / 1_000_000, 2);
        $tz = (string) config('attendance.timezone', config('app.timezone', 'Asia/Makassar'));

        return response()->json([
            'status' => $dbOk ? 'ok' : 'degraded',
            'timestamp' => CarbonImmutable::now($tz)->toIso8601String(),
            'checks' => [
                'database' => [
                    'ok' => $dbOk,
                    'latency_ms' => $latencyMs,
                ],
            ],
        ], $dbOk ? 200 : 503);
    }
}
