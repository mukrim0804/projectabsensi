<?php

namespace App\Http\Controllers;

use App\Http\Requests\CheckInRequest;
use App\Http\Requests\SyncOfficeRequest;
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
                'syncOffice' => route('attendance.office.sync', [], false),
                'checkIn' => route('attendance.check-in', [], false),
                'encryptedBlobBase' => '/api/attendance',
                'purgeNow' => route('attendance.purge-now', [], false),
                'reset' => route('attendance.reset', [], false),
            ],
        ]);
    }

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
     * Reposition the visitor's simulated office location relative to their real-time GPS anchor.
     */
    public function syncOffice(SyncOfficeRequest $request): JsonResponse
    {
        $token = $this->attendanceService->resolveSandboxToken($request);
        $validated = $request->validated();

        $result = $this->attendanceService->syncSimulatedOffice(
            $token,
            (float) $validated['anchor_lat'],
            (float) $validated['anchor_lng'],
            (string) $validated['preset_key']
        );

        return response()
            ->json($result)
            ->header('X-Attendance-Latency-Ms', (string) $result['latency_ms']);
    }

    /**
     * Process an anti-fraud check-in attempt with optional E2EE Timemark photo.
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
     * Return raw encrypted ciphertext (.enc) for HRD client-side decryption or developer audit.
     */
    public function encryptedBlob(Request $request, int $attendance): JsonResponse
    {
        $token = $this->attendanceService->resolveSandboxToken($request);
        $result = $this->attendanceService->getEncryptedBlobForAttendance($token, $attendance);

        return response()
            ->json($result['payload'], $result['http_status'])
            ->header('X-E2EE-Server-Can-Decrypt', 'false');
    }

    /**
     * Instant privacy wipe: immediately delete all encrypted photos & records for this visitor.
     */
    public function purgeNow(Request $request): JsonResponse
    {
        $token = $this->attendanceService->resolveSandboxToken($request);
        $result = $this->attendanceService->purgeNow($token);

        return response()->json([
            'message' => "Semua data Anda ({$result['deleted_files']} foto terenkripsi & {$result['deleted_records']} riwayat) telah dihapus permanen dari server.",
            'deleted_files' => $result['deleted_files'],
            'deleted_records' => $result['deleted_records'],
            'state' => $result['state'],
            'trace' => $result['trace'],
            'latency_ms' => $result['latency_ms'],
        ]);
    }

    /**
     * Reset visitor sandbox back to initial pre-seeded records.
     */
    public function reset(Request $request): JsonResponse
    {
        $token = $this->attendanceService->resolveSandboxToken($request);
        $result = $this->attendanceService->resetSandbox($token);

        return response()
            ->json([
                'message' => 'Data demo berhasil dikembalikan ke kondisi awal (file terenkripsi lama juga dihapus).',
                'state' => $result['state'],
                'trace' => $result['trace'],
                'latency_ms' => $result['latency_ms'],
            ])
            ->header('X-Attendance-Latency-Ms', (string) $result['latency_ms']);
    }
}
