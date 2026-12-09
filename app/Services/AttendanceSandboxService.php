<?php

namespace App\Services;

use App\Models\Attendance;
use App\Models\OfficeLocation;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AttendanceSandboxService
{
    public const SESSION_KEY = 'attendance_sandbox_token';

    public function __construct(
        private readonly HaversineCalculator $haversine,
        private readonly EphemeralVaultService $vault,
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

    public function photoTtlMinutes(): int
    {
        return max(1, (int) config('attendance.photo_ttl_minutes', 10));
    }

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
     * Auto-seed office location and initial baseline audit trail if visitor sandbox is empty.
     *
     * @return array{seeded: bool, office: OfficeLocation, trace: array<int, array<string, mixed>>}
     */
    public function ensureSeeded(string $sandboxToken): array
    {
        $purged = $this->vault->purgeExpired($this->now());

        $office = OfficeLocation::query()
            ->where('sandbox_token', $sandboxToken)
            ->first();

        if ($office !== null) {
            $trace = [
                [
                    'step' => 'SANDBOX_SESSION',
                    'status' => 'OK',
                    'detail' => __('attendance.api.sandbox_active_detail', [
                        'token' => $sandboxToken,
                        'radius' => $office->radius_meters,
                    ]),
                ],
            ];

            if ($purged['purged_records'] > 0) {
                $trace[] = [
                    'step' => 'AUTO_PURGE_10M',
                    'status' => 'WARN',
                    'detail' => __('attendance.api.auto_purge_detail', [
                        'ttl' => $this->photoTtlMinutes(),
                        'files' => $purged['deleted_files'],
                    ]),
                ];
            }

            return [
                'seeded' => false,
                'office' => $office,
                'trace' => $trace,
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
                    'detail' => __('attendance.api.sandbox_seeded_detail', [
                        'token' => $sandboxToken,
                        'radius' => $office->radius_meters,
                    ]),
                ],
                [
                    'step' => 'PRIVACY_POLICY_10M',
                    'status' => 'OK',
                    'detail' => __('attendance.api.privacy_policy_detail', [
                        'ttl' => $this->photoTtlMinutes(),
                    ]),
                ],
            ],
        ];
    }

    /**
     * Reposition the simulated office location relative to the user's real-time GPS anchor.
     */
    public function syncSimulatedOffice(
        string $sandboxToken,
        float $anchorLat,
        float $anchorLng,
        string $presetKey
    ): array {
        $startedAt = microtime(true);
        $seedInfo = $this->ensureSeeded($sandboxToken);
        /** @var OfficeLocation $office */
        $office = $seedInfo['office'];

        $preset = collect(config('attendance.presets', []))->firstWhere('key', $presetKey);
        $targetDistance = (float) ($preset['distance_meters'] ?? 15.0);
        $bearing = (float) ($preset['bearing_deg'] ?? 45.0);
        $shortLabel = $this->localizedPresetField(
            $presetKey,
            'short_label',
            (string) ($preset['short_label'] ?? 'Kantor Dekat (~15m)')
        );

        $dest = $this->haversine->destinationPoint($anchorLat, $anchorLng, $targetDistance, $bearing);
        $verifiedDistance = $this->haversine->distanceMeters(
            $anchorLat,
            $anchorLng,
            $dest['latitude'],
            $dest['longitude']
        );

        $office->forceFill([
            'name' => __('attendance.office.synced_name', ['label' => $shortLabel]),
            'latitude' => $dest['latitude'],
            'longitude' => $dest['longitude'],
        ])->save();

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        return [
            'office' => [
                'id' => $office->id,
                'name' => $this->localizeStoredOfficeName($office->name),
                'latitude' => $office->latitude,
                'longitude' => $office->longitude,
                'latitude_formatted' => $this->haversine->formatDecimal7($office->latitude),
                'longitude_formatted' => $this->haversine->formatDecimal7($office->longitude),
                'radius_meters' => $office->radius_meters,
            ],
            'preset_key' => $presetKey,
            'verified_distance_meters' => $verifiedDistance,
            'latency_ms' => $latencyMs,
            'trace' => [
                [
                    'step' => 'OFFICE_SIMULATION_SYNC',
                    'status' => $verifiedDistance <= $office->radius_meters ? 'OK' : 'WARN',
                    'detail' => __('attendance.api.office_sync_detail', [
                        'dist' => number_format($verifiedDistance, 1, '.', ''),
                        'lat' => $this->haversine->formatDecimal7($office->latitude),
                        'lng' => $this->haversine->formatDecimal7($office->longitude),
                        'radius' => $office->radius_meters,
                    ]),
                ],
            ],
        ];
    }

    /**
     * Reset visitor sandbox back to initial pre-seeded baseline + wipe all ephemeral files.
     */
    public function resetSandbox(string $sandboxToken): array
    {
        $startedAt = microtime(true);
        $deletedFiles = $this->vault->purgeSandboxDirectory($sandboxToken);

        $office = DB::transaction(function () use ($sandboxToken): OfficeLocation {
            Attendance::query()->where('sandbox_token', $sandboxToken)->delete();
            OfficeLocation::query()->where('sandbox_token', $sandboxToken)->delete();

            return $this->seedFreshData($sandboxToken);
        });

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        return [
            'state' => $this->getState($sandboxToken),
            'deleted_files' => $deletedFiles,
            'latency_ms' => $latencyMs,
            'trace' => [
                [
                    'step' => 'SANDBOX_RESET',
                    'status' => 'OK',
                    'detail' => __('attendance.api.reset_trace_detail', [
                        'token' => $sandboxToken,
                        'files' => $deletedFiles,
                    ]),
                ],
                [
                    'step' => 'PERIMETER_RESTORED',
                    'status' => 'OK',
                    'detail' => __('attendance.api.perimeter_restored_detail', [
                        'radius' => $office->radius_meters,
                    ]),
                ],
            ],
        ];
    }

    /**
     * Instant Privacy Wipe ("Hapus Data Sekarang"):
     * Immediately destroys ALL encrypted .enc files and ALL attendance records for this sandbox.
     */
    public function purgeNow(string $sandboxToken): array
    {
        $startedAt = microtime(true);
        $deletedFiles = $this->vault->purgeSandboxDirectory($sandboxToken);

        $deletedRecords = DB::transaction(function () use ($sandboxToken): int {
            $count = Attendance::query()->where('sandbox_token', $sandboxToken)->delete();

            // Keep an empty office perimeter shell so UI stays interactive without re-seeding old rows
            if (! OfficeLocation::query()->where('sandbox_token', $sandboxToken)->exists()) {
                $officeCfg = config('attendance.office');
                OfficeLocation::query()->create([
                    'sandbox_token' => $sandboxToken,
                    'name' => (string) $officeCfg['name'],
                    'latitude' => (float) $officeCfg['latitude'],
                    'longitude' => (float) $officeCfg['longitude'],
                    'radius_meters' => (int) $officeCfg['radius_meters'],
                ]);
            }

            return $count;
        });

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        return [
            'deleted_files' => $deletedFiles,
            'deleted_records' => $deletedRecords,
            'latency_ms' => $latencyMs,
            'state' => $this->getState($sandboxToken),
            'trace' => [
                [
                    'step' => 'INSTANT_WIPE_COMPLETE',
                    'status' => 'WARN',
                    'detail' => __('attendance.api.wipe_trace_detail', [
                        'files' => $deletedFiles,
                        'records' => $deletedRecords,
                    ]),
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
        $activeVaultCount = $attendances->filter(
            fn (Attendance $row): bool => $row->encrypted_photo_path !== null && $row->photo_purged_at === null
        )->count();

        $presets = collect(config('attendance.presets', []))->map(function (array $preset): array {
            $key = (string) $preset['key'];

            return [
                'key' => $key,
                'label' => $this->localizedPresetField($key, 'label', (string) $preset['label']),
                'short_label' => $this->localizedPresetField($key, 'short_label', (string) $preset['short_label']),
                'badge' => $preset['badge'],
                'distance_meters' => (float) $preset['distance_meters'],
                'bearing_deg' => (float) ($preset['bearing_deg'] ?? 45.0),
                'expected_status' => $preset['expected_status'],
                'description' => $this->localizedPresetField($key, 'description', (string) $preset['description']),
                'latitude' => (float) $preset['latitude'],
                'longitude' => (float) $preset['longitude'],
                'latitude_formatted' => $this->haversine->formatDecimal7((float) $preset['latitude']),
                'longitude_formatted' => $this->haversine->formatDecimal7((float) $preset['longitude']),
                'estimated_distance_meters' => (float) $preset['distance_meters'],
            ];
        })->values()->all();

        return [
            'sandbox_token' => $sandboxToken,
            'default_employee_name' => (string) config('attendance.default_employee_name', 'Raka Mahendra'),
            'photo_ttl_minutes' => $this->photoTtlMinutes(),
            'hrd_demo_pin' => (string) config('attendance.hrd_demo_pin', 'HRD-2026'),
            'clock' => $this->getServerClockPayload(),
            'office' => [
                'id' => $office->id,
                'name' => $this->localizeStoredOfficeName($office->name),
                'code' => (string) config('attendance.office.code', 'STN-GF-01'),
                'address' => __('attendance.office.default_address'),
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
                'active_encrypted_photos' => $activeVaultCount,
            ],
            'attendances' => $attendances->map(
                fn (Attendance $record): array => $this->serializeAttendance($record, $office->radius_meters)
            )->values()->all(),
        ];
    }

    /**
     * Evaluate and persist an anti-fraud attendance check-in attempt with optional E2EE Timemark photo.
     */
    public function recordCheckIn(string $sandboxToken, array $payload): array
    {
        $startedAt = microtime(true);
        $seedInfo = $this->ensureSeeded($sandboxToken);
        /** @var OfficeLocation $office */
        $office = $seedInfo['office'];

        // 1. Authoritative server timestamp (completely ignores client clock)
        $serverNow = $this->now();
        $employeeName = trim((string) $payload['employee_name']);
        $normalizedName = mb_strtolower($employeeName);
        $dayStart = $serverNow->startOfDay()->format('Y-m-d H:i:s');
        $dayEnd = $serverNow->endOfDay()->format('Y-m-d H:i:s');

        $maxValidPerDay = max(1, (int) config('attendance.max_valid_per_day', 1));
        $maxRejectedPerDay = max(1, (int) config('attendance.max_rejected_per_day', 2));

        // 2. Daily Anti-Spam Quota Check (per employee per authoritative server day)
        $todayRecords = Attendance::query()
            ->where('sandbox_token', $sandboxToken)
            ->whereBetween('server_timestamp', [$dayStart, $dayEnd])
            ->whereRaw('LOWER(TRIM(employee_name)) = ?', [$normalizedName])
            ->orderByDesc('server_timestamp')
            ->get();

        $validTodayRecords = $todayRecords->where('status', Attendance::STATUS_VALID);
        $rejectedTodayCount = $todayRecords->where('status', Attendance::STATUS_REJECTED)->count();

        if ($validTodayRecords->count() >= $maxValidPerDay) {
            $existingValid = $validTodayRecords->first();
            $existingTime = $existingValid
                ? CarbonImmutable::parse($existingValid->server_timestamp, $this->timezone())->format('H:i:s')
                : $serverNow->format('H:i:s');
            $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

            $this->logSecurityEvent('warning', 'checkin.duplicate_blocked', [
                'sandbox_token' => $sandboxToken,
                'employee_hash' => substr(hash('sha256', $normalizedName), 0, 12),
                'status' => 'BLOCKED_DUPLICATE',
                'http_status' => 409,
                'valid_today_count' => $validTodayRecords->count(),
                'rejected_today_count' => $rejectedTodayCount,
                'latency_ms' => $latencyMs,
            ]);

            return [
                'accepted' => false,
                'http_status' => 409,
                'code' => 'ALREADY_CHECKED_IN_TODAY',
                'message' => __('attendance.api.duplicate_message', [
                    'name' => $employeeName,
                    'time' => $existingTime,
                    'tz' => $this->timezoneLabel(),
                    'max' => $maxValidPerDay,
                ]),
                'evaluation' => [
                    'status' => 'BLOCKED_DUPLICATE',
                    'valid_today_count' => $validTodayRecords->count(),
                    'rejected_today_count' => $rejectedTodayCount,
                    'max_valid_per_day' => $maxValidPerDay,
                    'max_rejected_per_day' => $maxRejectedPerDay,
                    'server_timestamp' => $serverNow->format('Y-m-d H:i:s'),
                    'server_time' => $serverNow->format('H:i:s'),
                    'timezone_label' => $this->timezoneLabel(),
                    'client_time_ignored' => true,
                    'distance_meters' => 0.0,
                ],
                'trace' => [
                    [
                        'step' => 'DAILY_QUOTA_GUARD_409',
                        'status' => 'FAIL',
                        'detail' => __('attendance.api.duplicate_trace', [
                            'name' => $employeeName,
                            'time' => $existingTime,
                        ]),
                    ],
                ],
                'latency_ms' => $latencyMs,
                'state' => $this->getState($sandboxToken),
            ];
        }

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

        // 3. High-precision coordinates (DECIMAL 10,7) & Backend Haversine distance
        $submittedLat = round((float) $payload['latitude'], 7);
        $submittedLng = round((float) $payload['longitude'], 7);

        $distanceMeters = $this->haversine->distanceMeters(
            $office->latitude,
            $office->longitude,
            $submittedLat,
            $submittedLng
        );

        $allowedRadius = (int) $office->radius_meters;
        $isWithinRadius = $distanceMeters <= $allowedRadius;
        $excessMeters = $isWithinRadius ? 0.0 : round($distanceMeters - $allowedRadius, 2);

        // 4. Anti-Spam Guard for Repeated Invalid Attempts (> 2 REJECTED per day)
        if (! $isWithinRadius && $rejectedTodayCount >= $maxRejectedPerDay) {
            $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

            $this->logSecurityEvent('warning', 'checkin.rejected_quota_blocked', [
                'sandbox_token' => $sandboxToken,
                'employee_hash' => substr(hash('sha256', $normalizedName), 0, 12),
                'status' => 'BLOCKED_SPAM_REJECTED',
                'http_status' => 429,
                'distance_meters' => $distanceMeters,
                'allowed_radius_meters' => $allowedRadius,
                'excess_meters' => $excessMeters,
                'rejected_today_count' => $rejectedTodayCount,
                'clock_tamper_detected' => $clockTamperDetected,
                'latency_ms' => $latencyMs,
            ]);

            return [
                'accepted' => false,
                'http_status' => 429,
                'code' => 'REJECTED_LIMIT_REACHED',
                'needs_hrd_contact' => true,
                'message' => __('attendance.api.rejected_limit_message', [
                    'max' => $maxRejectedPerDay,
                    'name' => $employeeName,
                    'dist' => number_format($distanceMeters, 1, '.', ''),
                    'radius' => $allowedRadius,
                ]),
                'evaluation' => [
                    'status' => 'BLOCKED_SPAM_REJECTED',
                    'distance_meters' => $distanceMeters,
                    'allowed_radius_meters' => $allowedRadius,
                    'excess_meters' => $excessMeters,
                    'valid_today_count' => $validTodayRecords->count(),
                    'rejected_today_count' => $rejectedTodayCount,
                    'max_valid_per_day' => $maxValidPerDay,
                    'max_rejected_per_day' => $maxRejectedPerDay,
                    'needs_hrd_contact' => true,
                    'server_timestamp' => $serverNow->format('Y-m-d H:i:s'),
                    'server_time' => $serverNow->format('H:i:s'),
                    'timezone_label' => $this->timezoneLabel(),
                    'client_time_ignored' => true,
                ],
                'trace' => [
                    [
                        'step' => 'REJECTED_LIMIT_GUARD_429',
                        'status' => 'FAIL',
                        'detail' => __('attendance.api.rejected_limit_trace', [
                            'name' => $employeeName,
                            'count' => $rejectedTodayCount,
                            'max' => $maxRejectedPerDay,
                            'dist' => number_format($distanceMeters, 1, '.', ''),
                            'radius' => $allowedRadius,
                        ]),
                    ],
                ],
                'latency_ms' => $latencyMs,
                'state' => $this->getState($sandboxToken),
            ];
        }

        $status = $isWithinRadius ? Attendance::STATUS_VALID : Attendance::STATUS_REJECTED;
        $newRejectedCount = $isWithinRadius ? $rejectedTodayCount : ($rejectedTodayCount + 1);
        $remainingRejectedQuota = max(0, $maxRejectedPerDay - $newRejectedCount);

        $rejectionReason = $isWithinRadius
            ? null
            : __('attendance.api.rejection_reason', [
                'dist' => number_format($distanceMeters, 2, '.', ''),
                'radius' => $allowedRadius,
                'excess' => number_format($excessMeters, 2, '.', ''),
            ]);

        $locationLabel = isset($payload['location_label']) && is_string($payload['location_label']) && trim($payload['location_label']) !== ''
            ? trim($payload['location_label'])
            : ($isWithinRadius ? __('attendance.office.in_radius_label') : __('attendance.office.out_radius_label'));

        $gpsSource = (string) ($payload['gps_source'] ?? 'REALTIME_GPS');
        $photoSource = (string) ($payload['photo_source'] ?? 'NONE');

        // 4. Optional E2EE Ephemeral Encrypted Photo Vault (max 10 minutes TTL)
        $encryptedPhotoPath = null;
        $encryptionAlg = null;
        $encryptionIv = null;
        $wrappedKey = null;
        $photoSha256 = null;
        $photoSizeBytes = 0;
        $photoExpiresAt = null;
        $ciphertextPreview = null;

        if (! empty($payload['encrypted_payload_b64'])) {
            $stored = $this->vault->storeEncryptedBlob(
                $sandboxToken,
                (string) $payload['encrypted_payload_b64']
            );
            $encryptedPhotoPath = $stored['relative_path'];
            $photoSizeBytes = $stored['size_bytes'];
            $ciphertextPreview = $stored['ciphertext_preview'];
            $encryptionAlg = (string) ($payload['encryption_alg'] ?? 'RSA-OAEP-2048+AES-256-GCM');
            $encryptionIv = (string) $payload['encryption_iv_b64'];
            $wrappedKey = (string) $payload['wrapped_key_b64'];
            $photoSha256 = isset($payload['photo_sha256']) ? (string) $payload['photo_sha256'] : null;
            $photoExpiresAt = $serverNow->addMinutes($this->photoTtlMinutes())->format('Y-m-d H:i:s');
            if ($photoSource === 'NONE') {
                $photoSource = 'LIVE_CAMERA';
            }
        }

        // 5. Persist BOTH VALID and REJECTED attempts into security audit trail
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
            'gps_source' => $gpsSource,
            'photo_source' => $photoSource,
            'encrypted_photo_path' => $encryptedPhotoPath,
            'encryption_alg' => $encryptionAlg,
            'encryption_iv' => $encryptionIv,
            'wrapped_key' => $wrappedKey,
            'photo_sha256' => $photoSha256,
            'photo_size_bytes' => $photoSizeBytes,
            'photo_expires_at' => $photoExpiresAt,
            'rejection_reason' => $rejectionReason,
            'client_reported_time' => $clientReportedRaw !== '' ? $clientReportedRaw : null,
            'clock_skew_seconds' => $clockSkewSeconds,
        ]);

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        $this->logSecurityEvent(
            $isWithinRadius && ! $clockTamperDetected ? 'info' : 'warning',
            $isWithinRadius ? 'checkin.valid' : 'checkin.perimeter_violation',
            [
                'attendance_id' => $record->id,
                'sandbox_token' => $sandboxToken,
                'employee_hash' => substr(hash('sha256', $normalizedName), 0, 12),
                'status' => $status,
                'http_status' => $isWithinRadius ? 201 : 422,
                'distance_meters' => $distanceMeters,
                'allowed_radius_meters' => $allowedRadius,
                'excess_meters' => $excessMeters,
                'gps_source' => $gpsSource,
                'photo_encrypted_e2ee' => $encryptedPhotoPath !== null,
                'clock_skew_seconds' => $clockSkewSeconds,
                'clock_tamper_detected' => $clockTamperDetected,
                'latency_ms' => $latencyMs,
            ]
        );

        $skewMinutes = (int) round($clockSkewSeconds / 60);
        $skewSigned = ($skewMinutes > 0 ? '+' : '').$skewMinutes;

        $trace = [
            [
                'step' => 'CLOCK_AUTHORITY',
                'status' => $clockTamperDetected ? 'WARN' : 'OK',
                'detail' => $clockTamperDetected
                    ? __('attendance.api.clock_tamper_trace', [
                        'skew' => $skewSigned,
                        'time' => $serverNow->format('H:i:s'),
                        'tz' => $this->timezoneLabel(),
                    ])
                    : __('attendance.api.clock_ok_trace', [
                        'time' => $serverNow->format('H:i:s'),
                        'tz' => $this->timezoneLabel(),
                    ]),
            ],
            [
                'step' => 'HAVERSINE_DISTANCE',
                'status' => $isWithinRadius ? 'OK' : 'FAIL',
                'detail' => __('attendance.api.haversine_trace', [
                    'source' => $gpsSource,
                    'dist' => number_format($distanceMeters, 2, '.', ''),
                    'radius' => $allowedRadius,
                    'delta' => $isWithinRadius
                        ? __('attendance.api.haversine_safe', [
                            'margin' => number_format($allowedRadius - $distanceMeters, 2, '.', ''),
                        ])
                        : __('attendance.api.haversine_over', [
                            'excess' => number_format($excessMeters, 2, '.', ''),
                        ]),
                ]),
            ],
        ];

        if ($encryptedPhotoPath !== null) {
            $trace[] = [
                'step' => 'E2EE_VAULT_STORED',
                'status' => 'OK',
                'detail' => __('attendance.api.e2ee_stored_trace', [
                    'kb' => number_format($photoSizeBytes / 1024, 1, '.', ''),
                    'alg' => $encryptionAlg,
                    'ttl' => $this->photoTtlMinutes(),
                ]),
            ];
        }

        $trace[] = [
            'step' => 'AUDIT_TRAIL_INSERT',
            'status' => $isWithinRadius ? 'OK' : 'WARN',
            'detail' => __('attendance.api.audit_insert_trace', [
                'id' => $record->id,
                'status' => $status,
            ]),
        ];

        $e2eeNote = $encryptedPhotoPath !== null
            ? __('attendance.api.e2ee_note', ['ttl' => $this->photoTtlMinutes()])
            : '';

        $rejectedGuidance = $remainingRejectedQuota > 0
            ? __('attendance.api.rejected_guidance_remaining', [
                'count' => $newRejectedCount,
                'max' => $maxRejectedPerDay,
                'radius' => $allowedRadius,
            ])
            : __('attendance.api.rejected_guidance_exhausted', [
                'count' => $newRejectedCount,
                'max' => $maxRejectedPerDay,
                'radius' => $allowedRadius,
            ]);

        return [
            'accepted' => $isWithinRadius,
            'http_status' => $isWithinRadius ? 201 : 422,
            'needs_hrd_contact' => ! $isWithinRadius && $remainingRejectedQuota === 0,
            'message' => $isWithinRadius
                ? __('attendance.api.checkin_valid_message', [
                    'time' => $serverNow->format('H:i:s'),
                    'tz' => $this->timezoneLabel(),
                    'dist' => number_format($distanceMeters, 1, '.', ''),
                    'tamper' => $clockTamperDetected ? __('attendance.api.clock_tamper_note') : '',
                    'e2ee' => $e2eeNote,
                ])
                : __('attendance.api.checkin_rejected_message', [
                    'dist' => number_format($distanceMeters, 1, '.', ''),
                    'radius' => $allowedRadius,
                    'excess' => number_format($excessMeters, 1, '.', ''),
                    'guidance' => $rejectedGuidance,
                    'e2ee' => $e2eeNote,
                ]),
            'attendance' => $this->serializeAttendance($record, $allowedRadius),
            'evaluation' => [
                'status' => $status,
                'distance_meters' => $distanceMeters,
                'allowed_radius_meters' => $allowedRadius,
                'excess_meters' => $excessMeters,
                'remaining_margin_meters' => $isWithinRadius ? round($allowedRadius - $distanceMeters, 2) : 0.0,
                'valid_today_count' => $isWithinRadius ? 1 : $validTodayRecords->count(),
                'rejected_today_count' => $newRejectedCount,
                'remaining_rejected_quota' => $remainingRejectedQuota,
                'max_valid_per_day' => $maxValidPerDay,
                'max_rejected_per_day' => $maxRejectedPerDay,
                'server_timestamp' => $serverNow->format('Y-m-d H:i:s'),
                'server_time' => $serverNow->format('H:i:s'),
                'timezone_label' => $this->timezoneLabel(),
                'client_reported_time' => $clientReportedRaw,
                'client_time_ignored' => true,
                'clock_skew_seconds' => $clockSkewSeconds,
                'clock_tamper_detected' => $clockTamperDetected,
                'gps_source' => $gpsSource,
                'photo_encrypted_e2ee' => $encryptedPhotoPath !== null,
                'photo_expires_at' => $photoExpiresAt,
                'ciphertext_preview' => $ciphertextPreview,
                'formula' => 'Haversine (R = 6,371,000 m)',
            ],
            'trace' => $trace,
            'latency_ms' => $latencyMs,
            'state' => $this->getState($sandboxToken),
        ];
    }

    /**
     * Retrieve raw encrypted ciphertext blob for HRD client-side decryption or developer inspection.
     * Enforces 10-minute TTL strictly (returns HTTP 410 Gone after expiration).
     */
    public function getEncryptedBlobForAttendance(string $sandboxToken, int $attendanceId): array
    {
        $startedAt = microtime(true);
        $now = $this->now();
        $this->vault->purgeExpired($now);

        $record = Attendance::query()
            ->where('sandbox_token', $sandboxToken)
            ->where('id', $attendanceId)
            ->first();

        if ($record === null) {
            return [
                'http_status' => 404,
                'payload' => [
                    'code' => 'NOT_FOUND',
                    'message' => __('attendance.api.blob_not_found'),
                ],
            ];
        }

        if ($record->photo_purged_at !== null) {
            return [
                'http_status' => 410,
                'payload' => [
                    'code' => 'PHOTO_EXPIRED_AND_PURGED',
                    'message' => __('attendance.api.blob_purged', ['ttl' => $this->photoTtlMinutes()]),
                    'purged_at' => $record->photo_purged_at->format('Y-m-d H:i:s'),
                    'trace' => [
                        [
                            'step' => 'VAULT_410_GONE',
                            'status' => 'WARN',
                            'detail' => __('attendance.api.blob_purged_trace', ['id' => $record->id]),
                        ],
                    ],
                ],
            ];
        }

        if ($record->encrypted_photo_path === null) {
            return [
                'http_status' => 404,
                'payload' => [
                    'code' => 'NO_ENCRYPTED_PHOTO',
                    'message' => __('attendance.api.blob_no_photo'),
                ],
            ];
        }

        $expiresAt = CarbonImmutable::parse($record->photo_expires_at, $this->timezone());
        if ($now->greaterThanOrEqualTo($expiresAt)) {
            $this->vault->deleteFile($record->encrypted_photo_path);
            $record->forceFill([
                'encrypted_photo_path' => null,
                'encryption_iv' => null,
                'wrapped_key' => null,
                'photo_size_bytes' => 0,
                'photo_purged_at' => $now->format('Y-m-d H:i:s'),
            ])->save();

            return [
                'http_status' => 410,
                'payload' => [
                    'code' => 'PHOTO_EXPIRED_AND_PURGED',
                    'message' => __('attendance.api.blob_just_purged', ['ttl' => $this->photoTtlMinutes()]),
                ],
            ];
        }

        $ciphertextB64 = $this->vault->readEncryptedBlob($record->encrypted_photo_path);
        if ($ciphertextB64 === null) {
            return [
                'http_status' => 410,
                'payload' => [
                    'code' => 'BLOB_MISSING_OR_PURGED',
                    'message' => __('attendance.api.blob_missing'),
                ],
            ];
        }

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);
        $expiresInSeconds = max(0, (int) ($expiresAt->getTimestamp() - $now->getTimestamp()));

        return [
            'http_status' => 200,
            'payload' => [
                'attendance_id' => $record->id,
                'employee_name' => $record->employee_name,
                'encryption_alg' => $record->encryption_alg,
                'encryption_iv' => $record->encryption_iv,
                'wrapped_key' => $record->wrapped_key,
                'photo_sha256' => $record->photo_sha256,
                'photo_size_bytes' => $record->photo_size_bytes,
                'ciphertext_b64' => $ciphertextB64,
                'ciphertext_preview' => substr($ciphertextB64, 0, 140).'...',
                'expires_in_seconds' => $expiresInSeconds,
                'server_can_decrypt' => false,
                'latency_ms' => $latencyMs,
                'trace' => [
                    [
                        'step' => 'E2EE_BLOB_SERVED',
                        'status' => 'OK',
                        'detail' => __('attendance.api.blob_served_trace', [
                            'id' => $record->id,
                            'bytes' => $record->photo_size_bytes,
                        ]),
                    ],
                ],
            ],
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
                'location_label' => 'Kantor Dekat (~15m)',
                'gps_source' => 'REALTIME_GPS',
                'clock_skew_seconds' => 0,
                'client_reported_time' => null,
            ],
            [
                'employee_name' => 'Dimas Pratama',
                'lat' => -5.1466900,
                'lng' => 119.4337100,
                'minutes_ago' => 64,
                'location_label' => 'Kantor Agak Jauh (~150m)',
                'gps_source' => 'REALTIME_GPS',
                'clock_skew_seconds' => 0,
                'client_reported_time' => null,
            ],
            [
                'employee_name' => 'Siti Rahmawati',
                'lat' => -5.1475696,
                'lng' => 119.4328267,
                'minutes_ago' => 38,
                'location_label' => 'Kantor Dekat (~15m)',
                'gps_source' => 'REALTIME_GPS',
                'clock_skew_seconds' => -7200,
                'client_reported_time' => $now->subMinutes(38)->subHours(2)->toIso8601String(),
            ],
            [
                'employee_name' => 'Fajar Hidayat',
                'lat' => -5.1158695,
                'lng' => 119.4646553,
                'minutes_ago' => 16,
                'location_label' => 'Kantor Luar Kota (~5km)',
                'gps_source' => 'FALLBACK_DEFAULT',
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
                'gps_source' => $row['gps_source'],
                'photo_source' => 'NONE',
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
                // Fall back to explicit simulated offset
            }
        }

        if ($clientOffsetMinutes !== null && $clientOffsetMinutes !== 0) {
            return $clientOffsetMinutes * 60;
        }

        return 0;
    }

    private function serializeAttendance(Attendance $record, int $radiusMeters): array
    {
        $now = $this->now();
        $serverTime = CarbonImmutable::parse($record->server_timestamp, $this->timezone());
        $distance = (float) $record->distance_meters;
        $excess = max(0.0, round($distance - $radiusMeters, 2));
        $tamperThreshold = (int) config('attendance.clock_skew_warning_seconds', 30);
        $skewSeconds = (int) $record->clock_skew_seconds;

        $hasActivePhoto = $record->encrypted_photo_path !== null && $record->photo_purged_at === null;
        $expiresAtEpochMs = null;
        $expiresInSeconds = 0;

        if ($hasActivePhoto && $record->photo_expires_at !== null) {
            $exp = CarbonImmutable::parse($record->photo_expires_at, $this->timezone());
            $expiresAtEpochMs = (int) round($exp->getTimestampMs());
            $expiresInSeconds = max(0, (int) ($exp->getTimestamp() - $now->getTimestamp()));
            if ($expiresInSeconds === 0) {
                $hasActivePhoto = false;
            }
        }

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
            'location_label' => $this->localizeStoredLocationLabel($record->location_label),
            'gps_source' => $record->gps_source ?? 'FALLBACK_DEFAULT',
            'photo_source' => $record->photo_source ?? 'NONE',
            'has_encrypted_photo' => $hasActivePhoto,
            'photo_purged' => $record->photo_purged_at !== null,
            'encryption_alg' => $record->encryption_alg,
            'photo_sha256' => $record->photo_sha256,
            'photo_size_bytes' => (int) ($record->photo_size_bytes ?? 0),
            'photo_expires_at_epoch_ms' => $expiresAtEpochMs,
            'photo_expires_in_seconds' => $expiresInSeconds,
            'rejection_reason' => $record->rejection_reason,
            'client_reported_time' => $record->client_reported_time,
            'clock_skew_seconds' => $skewSeconds,
            'clock_tamper_detected' => abs($skewSeconds) >= $tamperThreshold,
        ];
    }

    private function localizedPresetField(string $presetKey, string $field, string $fallback): string
    {
        $translationKey = "attendance.presets.{$presetKey}.{$field}";
        $translated = __($translationKey);

        return is_string($translated) && $translated !== $translationKey ? $translated : $fallback;
    }

    private function localizeStoredOfficeName(string $rawName): string
    {
        $trimmed = trim($rawName);

        if ($trimmed === 'Kantor GeoField (Simulasi Jarak)' || $trimmed === 'GeoField Office (Distance Simulation)') {
            return __('attendance.office.default_name');
        }

        foreach (['in_office', 'outside_radius', 'out_of_town'] as $key) {
            $idLabel = __('attendance.presets.'.$key.'.short_label', [], 'id');
            $enLabel = __('attendance.presets.'.$key.'.short_label', [], 'en');

            if (
                $trimmed === "Kantor GeoField — {$idLabel}"
                || $trimmed === "GeoField Office — {$enLabel}"
                || $trimmed === "Kantor GeoField — {$enLabel}"
                || $trimmed === "GeoField Office — {$idLabel}"
            ) {
                return __('attendance.office.synced_name', [
                    'label' => __('attendance.presets.'.$key.'.short_label'),
                ]);
            }
        }

        return $rawName;
    }

    private function localizeStoredLocationLabel(?string $rawLabel): ?string
    {
        if ($rawLabel === null || trim($rawLabel) === '') {
            return $rawLabel;
        }

        $trimmed = trim($rawLabel);

        foreach (['in_office', 'outside_radius', 'out_of_town'] as $key) {
            $idLabel = __('attendance.presets.'.$key.'.short_label', [], 'id');
            $enLabel = __('attendance.presets.'.$key.'.short_label', [], 'en');
            if ($trimmed === $idLabel || $trimmed === $enLabel) {
                return __('attendance.presets.'.$key.'.short_label');
            }
        }

        if ($trimmed === 'Dalam Radius Kantor' || $trimmed === 'Inside Office Perimeter') {
            return __('attendance.office.in_radius_label');
        }

        if ($trimmed === 'Di Luar Radius Kantor' || $trimmed === 'Outside Office Perimeter') {
            return __('attendance.office.out_radius_label');
        }

        if ($trimmed === 'Koordinat Tidak Valid' || $trimmed === 'Invalid Coordinates') {
            return __('attendance.js.edge_location_label');
        }

        return $rawLabel;
    }

    /**
     * Emit structured JSON security telemetry without leaking raw PII or E2EE key/plaintext data.
     *
     * @param  array<string, mixed>  $context
     */
    private function logSecurityEvent(string $level, string $event, array $context): void
    {
        try {
            Log::channel('attendance_json')->log($level, $event, array_merge([
                'event' => $event,
            ], $context));
        } catch (Throwable) {
            // Never interrupt attendance processing if log storage is temporarily unwritable.
        }
    }
}
