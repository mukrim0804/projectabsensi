<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\OfficeLocation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Throwable;

class AttendanceSandboxService
{
    public const SESSION_KEY = 'attendance_sandbox_token';

    public function __construct(
        private readonly HaversineCalculator $haversine,
    ) {}

    /**
     * Resolve or create an isolated Zero-Auth Sandbox token in Laravel Session.
     */
    public function resolveSandboxToken(Request $request): string
    {
        $token = $request->session()->get(self::SESSION_KEY);

        if (! is_string($token) || ! preg_match('/^SBX-[A-F0-9]{4}$/', $token)) {
            $token = 'SBX-'.strtoupper(bin2hex(random_bytes(2)));
            $request->session()->put(self::SESSION_KEY, $token);
        }

        return $token;
    }

    /**
     * Current authoritative server time in configured attendance timezone.
     */
    public function now(): CarbonImmutable
    {
        return CarbonImmutable::now($this->timezone());
    }

    public function timezone(): string
    {
        return (string) config('attendance.timezone', 'Asia/Makassar');
    }

    public function timezoneLabel(): string
    {
        return (string) config('attendance.timezone_label', 'WITA (UTC+8)');
    }

    /**
     * Build standard server clock payload for live UI synchronization.
     */
    public function getServerClockPayload(?CarbonImmutable $moment = null): array
    {
        $now = $moment ?? $this->now();

        return [
            'server_iso' => $now->toIso8601String(),
            'server_datetime' => $now->format('Y-m-d H:i:s'),
            'server_time' => $now->format('H:i:s'),
            'server_date' => $now->format('d M Y'),
            'server_epoch_ms' => (int) round($now->getTimestampMs()),
            'timezone' => $this->timezone(),
            'timezone_label' => $this->timezoneLabel(),
            'utc_offset' => $now->format('P'),
        ];
    }

    /**
     * Auto-seed office location and initial audit trail if visitor sandbox is empty.
     *
     * @return array{seeded: bool, office: OfficeLocation, trace: array<int, array<string, mixed>>}
     */
    public function ensureSeeded(string $sandboxToken): array
    {
        $office = OfficeLocation::query()
            ->where('sandbox_token', $sandboxToken)
            ->first();

        if ($office !== null) {
            return [
                'seeded' => false,
                'office' => $office,
                'trace' => [
                    [
                        'step' => 'SANDBOX_SESSION',
                        'status' => 'OK',
                        'detail' => "Sesi Zero-Auth aktif ({$sandboxToken}); perimeter {$office->radius_meters}m dimuat dari SQLite.",
                    ],
                ],
            ];
        }

        $office = $this->seedFreshData($sandboxToken);

        return [
            'seeded' => true,
            'office' => $office,
            'trace' => [
                [
                    'step' => 'SANDBOX_AUTO_SEED',
                    'status' => 'OK',
                    'detail' => "Token baru {$sandboxToken} dibuat otomatis dengan 1 titik kantor (radius {$office->radius_meters}m) & 4 jejak audit awal.",
                ],
                [
                    'step' => 'CLOCK_AUTHORITY_SYNC',
                    'status' => 'OK',
                    'detail' => "Jam otoritas server disinkronkan ({$this->now()->format('H:i:s')} {$this->timezoneLabel()}).",
                ],
            ],
        ];
    }

    /**
     * Reset visitor sandbox back to initial pre-seeded baseline atomically.
     */
    public function resetSandbox(string $sandboxToken): array
    {
        $startedAt = microtime(true);

        $office = DB::transaction(function () use ($sandboxToken): OfficeLocation {
            Attendance::query()->where('sandbox_token', $sandboxToken)->delete();
            OfficeLocation::query()->where('sandbox_token', $sandboxToken)->delete();

            return $this->seedFreshData($sandboxToken);
        });

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        return [
            'state' => $this->getState($sandboxToken),
            'latency_ms' => $latencyMs,
            'trace' => [
                [
                    'step' => 'SANDBOX_RESET',
                    'status' => 'OK',
                    'detail' => "Seluruh log audit untuk {$sandboxToken} dibersihkan dalam transaksi DB & diisi ulang dengan 4 catatan awal.",
                ],
                [
                    'step' => 'PERIMETER_RESTORED',
                    'status' => 'OK',
                    'detail' => sprintf(
                        'Pusat kantor: (%s, %s) | Radius: %dm.',
                        $this->haversine->formatDecimal7($office->latitude),
                        $this->haversine->formatDecimal7($office->longitude),
                        $office->radius_meters
                    ),
                ],
            ],
        ];
    }

    /**
     * Build complete state payload for initial render & AJAX refreshes.
     */
    public function getState(string $sandboxToken): array
    {
        $seedInfo = $this->ensureSeeded($sandboxToken);
        /** @var OfficeLocation $office */
        $office = $seedInfo['office'];

        $attendances = Attendance::query()
            ->where('sandbox_token', $sandboxToken)
            ->orderByDesc('server_timestamp')
            ->orderByDesc('id')
            ->limit(50)
            ->get();

        $validCount = $attendances->where('status', Attendance::STATUS_VALID)->count();
        $rejectedCount = $attendances->where('status', Attendance::STATUS_REJECTED)->count();
        $tamperThreshold = (int) config('attendance.clock_skew_warning_seconds', 30);
        $tamperBlockedCount = $attendances->filter(
            fn (Attendance $row): bool => abs((int) $row->clock_skew_seconds) >= $tamperThreshold
        )->count();

        $presets = collect(config('attendance.presets', []))->map(function (array $preset) use ($office): array {
            $lat = (float) $preset['latitude'];
            $lng = (float) $preset['longitude'];
            $distance = $this->haversine->distanceMeters(
                $office->latitude,
                $office->longitude,
                $lat,
                $lng
            );

            return [
                'key' => $preset['key'],
                'label' => $preset['label'],
                'short_label' => $preset['short_label'],
                'badge' => $preset['badge'],
                'expected_status' => $distance <= $office->radius_meters
                    ? Attendance::STATUS_VALID
                    : Attendance::STATUS_REJECTED,
                'description' => $preset['description'],
                'latitude' => $lat,
                'longitude' => $lng,
                'latitude_formatted' => $this->haversine->formatDecimal7($lat),
                'longitude_formatted' => $this->haversine->formatDecimal7($lng),
                'estimated_distance_meters' => $distance,
                'excess_meters' => max(0.0, round($distance - $office->radius_meters, 2)),
            ];
        })->values()->all();

        return [
            'sandbox_token' => $sandboxToken,
            'default_employee_name' => (string) config('attendance.default_employee_name', 'Raka Mahendra'),
            'clock' => $this->getServerClockPayload(),
            'office' => [
                'id' => $office->id,
                'name' => $office->name,
                'code' => (string) config('attendance.office.code', 'STN-MKS-01'),
                'address' => (string) config('attendance.office.address', ''),
                'latitude' => $office->latitude,
                'longitude' => $office->longitude,
                'latitude_formatted' => $this->haversine->formatDecimal7($office->latitude),
                'longitude_formatted' => $this->haversine->formatDecimal7($office->longitude),
                'radius_meters' => $office->radius_meters,
            ],
            'presets' => $presets,
            'summary' => [
                'total_attempts' => $attendances->count(),
                'valid_count' => $validCount,
                'rejected_count' => $rejectedCount,
                'clock_tamper_blocked_count' => $tamperBlockedCount,
                'valid_rate' => $attendances->count() > 0
                    ? round(($validCount / $attendances->count()) * 100, 1)
                    : 0.0,
            ],
            'attendances' => $attendances->map(
                fn (Attendance $record): array => $this->serializeAttendance($record, $office->radius_meters)
            )->values()->all(),
        ];
    }

    /**
     * Evaluate and persist an anti-fraud attendance check-in attempt.
     *
     * Security guarantees:
     * 1. Any timestamp supplied by the client is NEVER trusted or stored as server_timestamp.
     * 2. Distance is calculated strictly on the backend using the Haversine formula.
     * 3. Out-of-radius attempts are still persisted with status = REJECTED for audit trail.
     */
    public function recordCheckIn(string $sandboxToken, array $payload): array
    {
        $startedAt = microtime(true);
        $seedInfo = $this->ensureSeeded($sandboxToken);
        /** @var OfficeLocation $office */
        $office = $seedInfo['office'];

        // 1. Authoritative server timestamp (completely ignores client clock)
        $serverNow = $this->now();
        $clientReportedRaw = isset($payload['client_reported_time']) && is_string($payload['client_reported_time'])
            ? trim($payload['client_reported_time'])
            : null;

        $clockSkewSeconds = $this->computeClockSkewSeconds(
            $serverNow,
            $clientReportedRaw,
            isset($payload['client_clock_offset_minutes']) ? (int) $payload['client_clock_offset_minutes'] : null
        );
        $tamperThreshold = (int) config('attendance.clock_skew_warning_seconds', 30);
        $clockTamperDetected = abs($clockSkewSeconds) >= $tamperThreshold;

        // 2. High-precision coordinates (DECIMAL 10,7)
        $submittedLat = round((float) $payload['latitude'], 7);
        $submittedLng = round((float) $payload['longitude'], 7);

        // 3. Backend Haversine distance calculation
        $distanceMeters = $this->haversine->distanceMeters(
            $office->latitude,
            $office->longitude,
            $submittedLat,
            $submittedLng
        );

        $allowedRadius = (int) $office->radius_meters;
        $isWithinRadius = $distanceMeters <= $allowedRadius;
        $excessMeters = $isWithinRadius ? 0.0 : round($distanceMeters - $allowedRadius, 2);
        $status = $isWithinRadius ? Attendance::STATUS_VALID : Attendance::STATUS_REJECTED;

        $rejectionReason = $isWithinRadius
            ? null
            : sprintf(
                'Di luar radius kantor (%s m; melebihi batas %dm sebesar +%s m).',
                number_format($distanceMeters, 2, '.', ''),
                $allowedRadius,
                number_format($excessMeters, 2, '.', '')
            );

        $locationLabel = isset($payload['location_label']) && is_string($payload['location_label']) && trim($payload['location_label']) !== ''
            ? trim($payload['location_label'])
            : ($isWithinRadius ? 'Titik Dalam Perimeter' : 'Titik Luar Perimeter');

        // 4. Persist BOTH VALID and REJECTED attempts into security audit trail
        $record = Attendance::query()->create([
            'sandbox_token' => $sandboxToken,
            'office_id' => $office->id,
            'employee_name' => trim((string) $payload['employee_name']),
            'submitted_lat' => $submittedLat,
            'submitted_lng' => $submittedLng,
            'distance_meters' => $distanceMeters,
            'server_timestamp' => $serverNow->format('Y-m-d H:i:s'),
            'status' => $status,
            'location_label' => $locationLabel,
            'rejection_reason' => $rejectionReason,
            'client_reported_time' => $clientReportedRaw !== '' ? $clientReportedRaw : null,
            'clock_skew_seconds' => $clockSkewSeconds,
        ]);

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        $trace = [
            [
                'step' => 'CLOCK_AUTHORITY',
                'status' => $clockTamperDetected ? 'WARN' : 'OK',
                'detail' => $clockTamperDetected
                    ? sprintf(
                        'Manipulasi jam klien terdeteksi (selisih %+d dtk / %+d mnt) -> DIABAIKAN. Server mengunci waktu resmi %s %s.',
                        $clockSkewSeconds,
                        (int) round($clockSkewSeconds / 60),
                        $serverNow->format('H:i:s'),
                        $this->timezoneLabel()
                    )
                    : sprintf(
                        'Parameter waktu klien diabaikan; waktu otoritas server dikunci ke %s %s.',
                        $serverNow->format('H:i:s'),
                        $this->timezoneLabel()
                    ),
            ],
            [
                'step' => 'COORDINATE_BOUNDS',
                'status' => 'OK',
                'detail' => sprintf(
                    'Koordinat WGS84 valid: (%s, %s) dalam rentang [-90..90, -180..180].',
                    $this->haversine->formatDecimal7($submittedLat),
                    $this->haversine->formatDecimal7($submittedLng)
                ),
            ],
            [
                'step' => 'HAVERSINE_DISTANCE',
                'status' => $isWithinRadius ? 'OK' : 'FAIL',
                'detail' => sprintf(
                    'Rumus Haversine (R=6,371,000m): jarak = %s m vs radius batas %dm (%s).',
                    number_format($distanceMeters, 2, '.', ''),
                    $allowedRadius,
                    $isWithinRadius
                        ? sprintf('sisa margin -%s m', number_format($allowedRadius - $distanceMeters, 2, '.', ''))
                        : sprintf('melebihi batas +%s m', number_format($excessMeters, 2, '.', ''))
                ),
            ],
            [
                'step' => 'AUDIT_TRAIL_INSERT',
                'status' => $isWithinRadius ? 'OK' : 'WARN',
                'detail' => sprintf(
                    'INSERT attendances #%d dengan status %s (jejak audit keamanan tersimpan).',
                    $record->id,
                    $status
                ),
            ],
        ];

        return [
            'accepted' => $isWithinRadius,
            'http_status' => $isWithinRadius ? 201 : 422,
            'message' => $isWithinRadius
                ? sprintf(
                    'Check-In VALID dicatat pada %s %s (jarak %s m dalam radius %dm).%s',
                    $serverNow->format('H:i:s'),
                    $this->timezoneLabel(),
                    number_format($distanceMeters, 2, '.', ''),
                    $allowedRadius,
                    $clockTamperDetected ? ' Upaya ubah jam browser diabaikan server.' : ''
                )
                : sprintf(
                    'Check-In DITOLAK (REJECTED): posisi %s m melebihi batas radius %dm (+%s m). Percobaan dicatat ke audit log dengan waktu server %s.',
                    number_format($distanceMeters, 2, '.', ''),
                    $allowedRadius,
                    number_format($excessMeters, 2, '.', ''),
                    $serverNow->format('H:i:s')
                ),
            'attendance' => $this->serializeAttendance($record, $allowedRadius),
            'evaluation' => [
                'status' => $status,
                'distance_meters' => $distanceMeters,
                'allowed_radius_meters' => $allowedRadius,
                'excess_meters' => $excessMeters,
                'remaining_margin_meters' => $isWithinRadius ? round($allowedRadius - $distanceMeters, 2) : 0.0,
                'server_timestamp' => $serverNow->format('Y-m-d H:i:s'),
                'server_time' => $serverNow->format('H:i:s'),
                'timezone_label' => $this->timezoneLabel(),
                'client_reported_time' => $clientReportedRaw,
                'client_time_ignored' => true,
                'clock_skew_seconds' => $clockSkewSeconds,
                'clock_tamper_detected' => $clockTamperDetected,
                'formula' => 'Haversine (R = 6,371,000 m)',
            ],
            'trace' => $trace,
            'latency_ms' => $latencyMs,
            'state' => $this->getState($sandboxToken),
        ];
    }

    /**
     * Seed baseline office location + 4 realistic audit records for a sandbox.
     */
    private function seedFreshData(string $sandboxToken): OfficeLocation
    {
        $officeCfg = config('attendance.office');
        $office = OfficeLocation::query()->create([
            'sandbox_token' => $sandboxToken,
            'name' => (string) $officeCfg['name'],
            'latitude' => (float) $officeCfg['latitude'],
            'longitude' => (float) $officeCfg['longitude'],
            'radius_meters' => (int) $officeCfg['radius_meters'],
        ]);

        $now = $this->now();
        $radius = $office->radius_meters;

        $seedRows = [
            [
                'employee_name' => 'Nadia Kusuma',
                'lat' => -5.1476120,
                'lng' => 119.4327780,
                'minutes_ago' => 92,
                'location_label' => 'Dalam Kantor (Lobby)',
                'clock_skew_seconds' => 0,
                'client_reported_time' => null,
            ],
            [
                'employee_name' => 'Dimas Pratama',
                'lat' => -5.1466900,
                'lng' => 119.4337100,
                'minutes_ago' => 64,
                'location_label' => 'Luar Radius (Parkir Blok B)',
                'clock_skew_seconds' => 0,
                'client_reported_time' => null,
            ],
            [
                'employee_name' => 'Siti Rahmawati',
                'lat' => -5.1475696,
                'lng' => 119.4328267,
                'minutes_ago' => 38,
                'location_label' => 'Dalam Kantor (15m)',
                'clock_skew_seconds' => -7200,
                'client_reported_time' => $now->subMinutes(38)->subHours(2)->toIso8601String(),
            ],
            [
                'employee_name' => 'Fajar Hidayat',
                'lat' => -5.1158695,
                'lng' => 119.4646553,
                'minutes_ago' => 16,
                'location_label' => 'Luar Kota (5km)',
                'clock_skew_seconds' => 0,
                'client_reported_time' => null,
            ],
        ];

        foreach ($seedRows as $row) {
            $distance = $this->haversine->distanceMeters(
                $office->latitude,
                $office->longitude,
                $row['lat'],
                $row['lng']
            );
            $isValid = $distance <= $radius;
            $excess = $isValid ? 0.0 : round($distance - $radius, 2);
            $serverMoment = $now->subMinutes($row['minutes_ago']);

            Attendance::query()->create([
                'sandbox_token' => $sandboxToken,
                'office_id' => $office->id,
                'employee_name' => $row['employee_name'],
                'submitted_lat' => $row['lat'],
                'submitted_lng' => $row['lng'],
                'distance_meters' => $distance,
                'server_timestamp' => $serverMoment->format('Y-m-d H:i:s'),
                'status' => $isValid ? Attendance::STATUS_VALID : Attendance::STATUS_REJECTED,
                'location_label' => $row['location_label'],
                'rejection_reason' => $isValid
                    ? null
                    : sprintf(
                        'Di luar radius kantor (%s m; melebihi batas %dm sebesar +%s m).',
                        number_format($distance, 2, '.', ''),
                        $radius,
                        number_format($excess, 2, '.', '')
                    ),
                'client_reported_time' => $row['client_reported_time'],
                'clock_skew_seconds' => $row['clock_skew_seconds'],
            ]);
        }

        return $office;
    }

    /**
     * Compute clock skew (client - server in seconds) purely for tamper-detection audit evidence.
     */
    private function computeClockSkewSeconds(
        CarbonImmutable $serverNow,
        ?string $clientReportedRaw,
        ?int $clientOffsetMinutes
    ): int {
        if ($clientReportedRaw !== null && $clientReportedRaw !== '') {
            try {
                $parsedClient = CarbonImmutable::parse($clientReportedRaw);

                return (int) round($parsedClient->getTimestamp() - $serverNow->getTimestamp());
            } catch (Throwable) {
                // Fall back to explicit simulated offset if client sent unparseable string
            }
        }

        if ($clientOffsetMinutes !== null && $clientOffsetMinutes !== 0) {
            return $clientOffsetMinutes * 60;
        }

        return 0;
    }

    /**
     * Serialize an Attendance model cleanly for JSON responses & Blade bootstrap.
     */
    private function serializeAttendance(Attendance $record, int $radiusMeters): array
    {
        $serverTime = CarbonImmutable::parse($record->server_timestamp, $this->timezone());
        $distance = (float) $record->distance_meters;
        $excess = max(0.0, round($distance - $radiusMeters, 2));
        $tamperThreshold = (int) config('attendance.clock_skew_warning_seconds', 30);
        $skewSeconds = (int) $record->clock_skew_seconds;

        return [
            'id' => $record->id,
            'office_id' => $record->office_id,
            'employee_name' => $record->employee_name,
            'submitted_lat' => (float) $record->submitted_lat,
            'submitted_lng' => (float) $record->submitted_lng,
            'submitted_lat_formatted' => $this->haversine->formatDecimal7((float) $record->submitted_lat),
            'submitted_lng_formatted' => $this->haversine->formatDecimal7((float) $record->submitted_lng),
            'distance_meters' => $distance,
            'excess_meters' => $excess,
            'allowed_radius_meters' => $radiusMeters,
            'server_timestamp' => $serverTime->format('Y-m-d H:i:s'),
            'server_time_short' => $serverTime->format('H:i:s'),
            'server_date_short' => $serverTime->format('d M Y'),
            'timezone_label' => $this->timezoneLabel(),
            'status' => $record->status,
            'location_label' => $record->location_label,
            'rejection_reason' => $record->rejection_reason,
            'client_reported_time' => $record->client_reported_time,
            'clock_skew_seconds' => $skewSeconds,
            'clock_tamper_detected' => abs($skewSeconds) >= $tamperThreshold,
        ];
    }
}
