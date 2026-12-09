<?php

namespace App\Http\Controllers;

use App\Http\Middleware\SetAppLocale;
use App\Http\Requests\CheckInRequest;
use App\Http\Requests\SyncOfficeRequest;
use App\Services\AttendanceSandboxService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class AttendanceController extends Controller
{
    public function __construct(
        private readonly AttendanceSandboxService $attendanceService,
    ) {}

    /**
     * Switch application locale and sync the cross-subdomain mukrim_lang cookie.
     */
    public function switchLocale(Request $request, string $locale): RedirectResponse
    {
        $locale = in_array($locale, SetAppLocale::SUPPORTED_LOCALES, true) ? $locale : 'id';

        SetAppLocale::queueLocaleCookie($request, $locale);

        $previous = url()->previous();
        $parsed = parse_url($previous);
        $target = route('attendance.index');

        $sameHost = empty($parsed['host'])
            || strtolower($parsed['host']) === strtolower((string) $request->getHost());
        $path = $parsed['path'] ?? '/';

        if ($previous !== '' && $sameHost && ! str_starts_with($path, '/lang/')) {
            $queryParams = [];
            if (! empty($parsed['query'])) {
                parse_str($parsed['query'], $queryParams);
                unset($queryParams['lang']);
            }

            $base = (! empty($parsed['scheme']) && ! empty($parsed['host']))
                ? $parsed['scheme'].'://'.$parsed['host'].(! empty($parsed['port']) ? ':'.$parsed['port'] : '')
                : '';

            $queryString = http_build_query($queryParams);
            $cleanPath = ($path === '/' && $base !== '') ? '' : $path;
            $prefix = $base.$cleanPath !== '' ? $base.$cleanPath : '/';
            $target = $prefix.($queryString !== '' ? '?'.$queryString : '');
        }

        return redirect()->to($target);
    }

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
            'i18n' => __('attendance.js'),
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
                    'detail' => __('attendance.api.clock_resync_detail', [
                        'time' => $clock['server_time'],
                        'tz' => $clock['timezone_label'],
                    ]),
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
            'message' => __('attendance.api.purge_message', [
                'files' => $result['deleted_files'],
                'records' => $result['deleted_records'],
            ]),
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
                'message' => __('attendance.api.reset_message'),
                'state' => $result['state'],
                'trace' => $result['trace'],
                'latency_ms' => $result['latency_ms'],
            ])
            ->header('X-Attendance-Latency-Ms', (string) $result['latency_ms']);
    }
}
