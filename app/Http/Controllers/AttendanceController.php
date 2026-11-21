<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckInRequest;
use App\Services\AttendanceSandboxService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceSandboxService $attendanceService,
    ) {}

    /**
     * Render the Zero-Auth Anti-Fraud Attendance live demo page.
     */
    public function index(Request $request): View
    {
        $token = $this->attendanceService->resolveSandboxToken($request);
        $seedMeta = $this->attendanceService->ensureSeeded($token);
        $state = $this->attendanceService->getState($token);

        return view('attendance.index', [
            'initialState' => $state,
            'initialSeedMeta' => [
                'seeded' => $seedMeta['seeded'],
                'trace' => $seedMeta['trace'],
            ],
            'endpoints' => [
                'state' => route('attendance.state', [], false),
                'serverTime' => route('attendance.server-time', [], false),
                'checkIn' => route('attendance.check-in', [], false),
                'reset' => route('attendance.reset', [], false),
            ],
        ]);
    }

    /**
     * Return current sandbox state as JSON.
     */
    public function state(Request $request): JsonResponse
    {
        $startedAt = microtime(true);
        $token = $this->attendanceService->resolveSandboxToken($request);
        $state = $this->attendanceService->getState($token);
        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        return response()->json([
            'state' => $state,
            'latency_ms' => $latencyMs,
        ])->header('X-Attendance-Latency-Ms', (string) $latencyMs);
    }

    /**
     * Authoritative server clock endpoint for live client drift resynchronization.
     */
    public function serverTime(): JsonResponse
    {
        $startedAt = microtime(true);
        $clock = $this->attendanceService->getServerClockPayload();
        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        return response()->json([
            'clock' => $clock,
            'latency_ms' => $latencyMs,
            'trace' => [
                [
                    'step' => 'CLOCK_RESYNC',
                    'status' => 'OK',
                    'detail' => "Sinkronisasi jam otoritas server: {$clock['server_time']} {$clock['timezone_label']}.",
                ],
            ],
        ])->header('X-Server-Authority-Time', $clock['server_iso']);
    }

    /**
     * Process an anti-fraud check-in attempt.
     * Returns HTTP 201 for VALID and HTTP 422 for REJECTED (still persisted to audit log).
     */
    public function checkIn(CheckInRequest $request): JsonResponse
    {
        $token = $this->attendanceService->resolveSandboxToken($request);
        $result = $this->attendanceService->recordCheckIn($token, $request->validated());

        return response()
            ->json($result, $result['http_status'])
            ->header('X-Attendance-Status', $result['evaluation']['status'])
            ->header('X-Haversine-Distance-Meters', (string) $result['evaluation']['distance_meters'])
            ->header('X-Server-Authority-Time', $result['evaluation']['server_timestamp'])
            ->header('X-Attendance-Latency-Ms', (string) $result['latency_ms']);
    }

    /**
     * Reset current visitor's Zero-Auth Sandbox back to initial pre-seeded records.
     */
    public function reset(Request $request): JsonResponse
    {
        $token = $this->attendanceService->resolveSandboxToken($request);
        $result = $this->attendanceService->resetSandbox($token);

        return response()
            ->json([
                'message' => 'Data sandbox berhasil direset ke kondisi awal (1 lokasi kantor + 4 log audit awal).',
                'state' => $result['state'],
                'trace' => $result['trace'],
                'latency_ms' => $result['latency_ms'],
            ])
            ->header('X-Attendance-Latency-Ms', (string) $result['latency_ms']);
    }
}
