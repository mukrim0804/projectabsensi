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
                    'detail' => "Sesi Zero-Auth aktif ({$sandboxToken}); radius perimeter {$office->radius_meters}m siap diuji.",
                ],
            ];

            if ($purged['purged_records'] > 0) {
                $trace[] = [
                    'step' => 'AUTO_PURGE_10M',
                    'status' => 'WARN',
                    'detail' => "Pembersihan otomatis TTL 10 menit menghapus {$purged['deleted_files']} file .enc kedaluwarsa.",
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
                    'detail' => "Token baru {$sandboxToken} dibuat dengan 1 kantor simulasi (radius {$office->radius_meters}m) & 4 catatan audit awal.",
                ],
                [
                    'step' => 'PRIVACY_POLICY_10M',
                    'status' => 'OK',
                    'detail' => "Vault E2EE aktif: foto Timemark dienkripsi RSA-OAEP+AES-256-GCM di browser & auto-hapus maks {$this->photoTtlMinutes()} menit.",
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
        $shortLabel = (string) ($preset['short_label'] ?? 'Kantor Dekat (~15m)');

        $dest = $this->haversine->destinationPoint($anchorLat, $anchorLng, $targetDistance, $bearing);
        $verifiedDistance = $this->haversine->distanceMeters(
            $anchorLat,
            $anchorLng,
            $dest['latitude'],
            $dest['longitude']
        );

        $office->forceFill([
            'name' => "Kantor GeoField — {$shortLabel}",
            'latitude' => $dest['latitude'],
            'longitude' => $dest['longitude'],
        ])->save();

        $latencyMs = round((microtime(true) - $startedAt) * 1000, 2);

        return [
            'office' => [
                'id' => $office->id,
                'name' => $office->name,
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
                    'detail' => sprintf(
                        'Kantor digeser %s m dari GPS pengguna ke (%s, %s) | radius batas %dm.',
                        number_format($verifiedDistance, 1, '.', ''),
                        $this->haversine->formatDecimal7($office->latitude),
                        $this->haversine->formatDecimal7($office->longitude),
                        $office->radius_meters
                    ),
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
                    'detail' => "Sandbox {$sandboxToken} direset: {$deletedFiles} file .enc dihapus & 4 catatan demo awal dimuat ulang.",
                ],
                [
                    'step' => 'PERIMETER_RESTORED',
                    'status' => 'OK',
                    'detail' => "Radius perimeter kantor kembali ke {$office->radius_meters}m.",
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
                    'detail' => "Penghapusan instan selesai: {$deletedFiles} file foto terenkripsi (.enc) & {$deletedRecords} record absensi dimusnahkan permanen (0 byte tersisa).",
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
            return [
                'key' => $preset['key'],
                'label' => $preset['label'],
                'short_label' => $preset['short_label'],
                'badge' => $preset['badge'],
                'distance_meters' => (float) $preset['distance_meters'],
                'bearing_deg' => (float) ($preset['bearing_deg'] ?? 45.0),
                'expected_status' => $preset['expected_status'],
                'description' => $preset['description'],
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
                'name' => $office->name,
                'code' => (string) config('attendance.office.code', 'STN-GF-01'),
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

            return [
                'accepted' => false,
                'http_status' => 409,
                'code' => 'ALREADY_CHECKED_IN_TODAY',
                'message' => sprintf(
                    'Absen hari ini sudah tercatat VALID untuk %s pada pukul %s %s. Setiap karyawan hanya dapat absen valid %d kali sehari.',
                    $employeeName,
                    $existingTime,
                    $this->timezoneLabel(),
                    $maxValidPerDay
                ),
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
                        'detail' => "Anti-spam aktif: \"{$employeeName}\" sudah absen VALID hari ini pukul {$existingTime}. Permintaan duplikat ditolak (HTTP 409).",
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

            return [
                'accepted' => false,
                'http_status' => 429,
                'code' => 'REJECTED_LIMIT_REACHED',
                'needs_hrd_contact' => true,
                'message' => sprintf(
                    'Batas maksimal %d kali absen tidak valid hari ini sudah tercapai untuk %s (jarak saat ini %s m, batas %dm). Mohon penuhi ketentuan lokasi di dalam radius kantor. Jika Anda sudah di kantor namun GPS tetap bermasalah, silakan hubungi Bagian Kepegawaian.',
                    $maxRejectedPerDay,
                    $employeeName,
                    number_format($distanceMeters, 1, '.', ''),
                    $allowedRadius
                ),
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
                        'detail' => sprintf(
                            'Anti-spam aktif: "%s" sudah mencapai %d/%d percobaan tidak valid hari ini (jarak %s m). Diminta memenuhi ketentuan radius 100m atau hubungi Bagian Kepegawaian.',
                            $employeeName,
                            $rejectedTodayCount,
                            $maxRejectedPerDay,
                            number_format($distanceMeters, 1, '.', '')
                        ),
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
            : sprintf(
                'Di luar radius kantor (%s m; melebihi batas %dm sebesar +%s m).',
                number_format($distanceMeters, 2, '.', ''),
                $allowedRadius,
                number_format($excessMeters, 2, '.', '')
            );

        $locationLabel = isset($payload['location_label']) && is_string($payload['location_label']) && trim($payload['location_label']) !== ''
            ? trim($payload['location_label'])
            : ($isWithinRadius ? 'Dalam Radius Kantor' : 'Di Luar Radius Kantor');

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

        $trace = [
            [
                'step' => 'CLOCK_AUTHORITY',
                'status' => $clockTamperDetected ? 'WARN' : 'OK',
                'detail' => $clockTamperDetected
                    ? sprintf(
                        'Jam perangkat digeser (%+d mnt) -> DIABAIKAN. Server mengunci waktu resmi %s %s.',
                        (int) round($clockSkewSeconds / 60),
                        $serverNow->format('H:i:s'),
                        $this->timezoneLabel()
                    )
                    : sprintf(
                        'Waktu klien diabaikan; jam otoritas server dikunci ke %s %s.',
                        $serverNow->format('H:i:s'),
                        $this->timezoneLabel()
                    ),
            ],
            [
                'step' => 'HAVERSINE_DISTANCE',
                'status' => $isWithinRadius ? 'OK' : 'FAIL',
                'detail' => sprintf(
                    'Haversine (%s): jarak %s m vs radius %dm (%s).',
                    $gpsSource,
                    number_format($distanceMeters, 2, '.', ''),
                    $allowedRadius,
                    $isWithinRadius
                        ? sprintf('aman -%s m', number_format($allowedRadius - $distanceMeters, 2, '.', ''))
                        : sprintf('lewat +%s m', number_format($excessMeters, 2, '.', ''))
                ),
            ],
        ];

        if ($encryptedPhotoPath !== null) {
            $trace[] = [
                'step' => 'E2EE_VAULT_STORED',
                'status' => 'OK',
                'detail' => sprintf(
                    'Foto disimpan sebagai ciphertext .enc (%s KB, %s). Server/developer tidak dapat mendekripsi; auto-hapus dalam %d menit.',
                    number_format($photoSizeBytes / 1024, 1, '.', ''),
                    $encryptionAlg,
                    $this->photoTtlMinutes()
                ),
            ];
        }

        $trace[] = [
            'step' => 'AUDIT_TRAIL_INSERT',
            'status' => $isWithinRadius ? 'OK' : 'WARN',
            'detail' => sprintf(
                'INSERT attendances #%d status %s (jejak audit keamanan tersimpan).',
                $record->id,
                $status
            ),
        ];

        $e2eeNote = $encryptedPhotoPath !== null
            ? " Foto dikunci E2EE & otomatis terhapus dalam {$this->photoTtlMinutes()} menit."
            : '';

        $rejectedGuidance = $remainingRejectedQuota > 0
            ? sprintf(
                ' (Percobaan tidak valid %d dari %d hari ini — mohon penuhi ketentuan berada di dalam radius %dm).',
                $newRejectedCount,
                $maxRejectedPerDay,
                $allowedRadius
            )
            : sprintf(
                ' (Percobaan tidak valid %d dari %d — batas maksimal tercapai. Mohon penuhi ketentuan radius %dm, atau jika GPS bermasalah silakan hubungi Bagian Kepegawaian).',
                $newRejectedCount,
                $maxRejectedPerDay,
                $allowedRadius
            );

        return [
            'accepted' => $isWithinRadius,
            'http_status' => $isWithinRadius ? 201 : 422,
            'needs_hrd_contact' => ! $isWithinRadius && $remainingRejectedQuota === 0,
            'message' => $isWithinRadius
                ? sprintf(
                    'Absen VALID dicatat pukul %s %s (jarak %s m). Kuota absen valid hari ini terpenuhi (1/1).%s%s',
                    $serverNow->format('H:i:s'),
                    $this->timezoneLabel(),
                    number_format($distanceMeters, 1, '.', ''),
                    $clockTamperDetected ? ' Jam perangkat yang diubah diabaikan server.' : '',
                    $e2eeNote
                )
                : sprintf(
                    'Absen DITOLAK: jarak %s m melewati batas %dm (+%s m).%s%s',
                    number_format($distanceMeters, 1, '.', ''),
                    $allowedRadius,
                    number_format($excessMeters, 1, '.', ''),
                    $rejectedGuidance,
                    $e2eeNote
                ),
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
                    'message' => 'Data absensi tidak ditemukan pada sesi sandbox Anda.',
                ],
            ];
        }

        if ($record->photo_purged_at !== null) {
            return [
                'http_status' => 410,
                'payload' => [
                    'code' => 'PHOTO_EXPIRED_AND_PURGED',
                    'message' => 'Foto terenkripsi telah melewati batas 10 menit dan sudah dihapus permanen dari server.',
                    'purged_at' => $record->photo_purged_at->format('Y-m-d H:i:s'),
                    'trace' => [
                        [
                            'step' => 'VAULT_410_GONE',
                            'status' => 'WARN',
                            'detail' => "Record #{$record->id} sudah kedaluwarsa & dihapus dari disk server (HTTP 410 Gone).",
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
                    'message' => 'Catatan absensi ini tidak memiliki lampiran foto terenkripsi.',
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
                    'message' => 'Batas 10 menit tercapai. File .enc baru saja dihapus otomatis dari server.',
                ],
            ];
        }

        $ciphertextB64 = $this->vault->readEncryptedBlob($record->encrypted_photo_path);
        if ($ciphertextB64 === null) {
            return [
                'http_status' => 410,
                'payload' => [
                    'code' => 'BLOB_MISSING_OR_PURGED',
                    'message' => 'File terenkripsi sudah tidak tersedia di penyimpanan sementara server.',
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
                        'detail' => "Server mengirim raw ciphertext .enc #{$record->id} ({$record->photo_size_bytes} B). Dekripsi hanya mungkin di browser Bagian Kepegawaian.",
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
            'location_label' => $record->location_label,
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
}
