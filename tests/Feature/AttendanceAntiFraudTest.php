<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\OfficeLocation;
use App\Services\EphemeralVaultService;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceAntiFraudTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        // Clean up any temporary test .enc vault files
        $vault = app(EphemeralVaultService::class);
        foreach (glob($vault->baseDir().DIRECTORY_SEPARATOR.'SBX-*', GLOB_ONLYDIR) ?: [] as $dir) {
            $vault->purgeSandboxDirectory(basename($dir));
        }

        CarbonImmutable::setTestNow();
        parent::tearDown();
    }

    public function test_homepage_auto_seeds_zero_auth_sandbox_without_login(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('GeoField Perimeter');
        $response->assertSee('Dalam Kantor');
        $response->assertSee('Luar Radius');
        $response->assertSee('Luar Kota');
        $response->assertSee('Hapus Data Sekarang');
        $response->assertSee('System Log');

        $this->assertSame(1, OfficeLocation::query()->count());
        $this->assertSame(4, Attendance::query()->count());
    }

    public function test_sync_simulated_office_repositions_office_relative_to_realtime_gps(): void
    {
        $this->get('/')->assertOk();

        // Simulate user in Jakarta requesting office 150m away
        $syncResponse = $this->postJson('/api/attendance/office/sync', [
            'anchor_lat' => -6.2087634,
            'anchor_lng' => 106.8455990,
            'preset_key' => 'outside_radius',
        ]);

        $syncResponse->assertOk()
            ->assertJsonPath('preset_key', 'outside_radius');

        $this->assertEqualsWithDelta(150.0, (float) $syncResponse->json('verified_distance_meters'), 1.0);

        // Now checking in from user's Jakarta GPS must be REJECTED (~150m > 100m)
        $checkIn = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Penguji GPS Jakarta',
            'latitude' => -6.2087634,
            'longitude' => 106.8455990,
            'gps_source' => 'REALTIME_GPS',
        ]);

        $checkIn->assertStatus(422)
            ->assertJsonPath('evaluation.status', 'REJECTED');
        $this->assertGreaterThan(100.0, (float) $checkIn->json('evaluation.distance_meters'));
    }

    public function test_check_in_stores_e2ee_ciphertext_and_enforces_10_minute_auto_purge(): void
    {
        $frozenStart = CarbonImmutable::create(2026, 11, 21, 10, 0, 0, 'Asia/Makassar');
        CarbonImmutable::setTestNow($frozenStart);

        $this->get('/')->assertOk();

        // Sync office 15m from user
        $this->postJson('/api/attendance/office/sync', [
            'anchor_lat' => -5.1476650,
            'anchor_lng' => 119.4327310,
            'preset_key' => 'in_office',
        ])->assertOk();

        $fakeCiphertext = base64_encode('OPAQUE_AES_GCM_ENCRYPTED_TIMEMARK_BYTES');
        $fakeWrappedKey = base64_encode('RSA_OAEP_WRAPPED_AES_KEY');
        $fakeIv = base64_encode('123456789012');
        $fakeSha = hash('sha256', 'sample-timemark-photo');

        $checkIn = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Raka Mahendra',
            'latitude' => -5.1476650,
            'longitude' => 119.4327310,
            'gps_source' => 'REALTIME_GPS',
            'photo_source' => 'LIVE_CAMERA',
            'encrypted_payload_b64' => $fakeCiphertext,
            'wrapped_key_b64' => $fakeWrappedKey,
            'encryption_iv_b64' => $fakeIv,
            'encryption_alg' => 'RSA-OAEP-2048+AES-256-GCM',
            'photo_sha256' => $fakeSha,
        ]);

        $checkIn->assertStatus(201)
            ->assertHeader('X-Attendance-Status', 'VALID')
            ->assertJsonPath('evaluation.photo_encrypted_e2ee', true)
            ->assertJsonPath('attendance.has_encrypted_photo', true);

        $attendanceId = (int) $checkIn->json('attendance.id');
        $record = Attendance::query()->findOrFail($attendanceId);
        $this->assertNotNull($record->encrypted_photo_path);

        // Within 10 minutes: encrypted blob endpoint returns raw ciphertext (server_can_decrypt = false)
        $blobRes = $this->getJson("/api/attendance/{$attendanceId}/encrypted-blob");
        $blobRes->assertOk()
            ->assertHeader('X-E2EE-Server-Can-Decrypt', 'false')
            ->assertJsonPath('ciphertext_b64', $fakeCiphertext)
            ->assertJsonPath('wrapped_key', $fakeWrappedKey)
            ->assertJsonPath('server_can_decrypt', false);

        // Advance time by 11 minutes -> auto-purge triggers and endpoint returns HTTP 410 Gone
        CarbonImmutable::setTestNow($frozenStart->addMinutes(11));

        $expiredRes = $this->getJson("/api/attendance/{$attendanceId}/encrypted-blob");
        $expiredRes->assertStatus(410)
            ->assertJsonPath('code', 'PHOTO_EXPIRED_AND_PURGED');

        $record->refresh();
        $this->assertNull($record->encrypted_photo_path);
        $this->assertNull($record->wrapped_key);
        $this->assertNotNull($record->photo_purged_at);
    }

    public function test_instant_purge_now_deletes_all_encrypted_files_and_records_immediately(): void
    {
        $this->get('/')->assertOk();

        $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Uji Hapus Instan',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
            'photo_source' => 'SIMULATED_SAMPLE',
            'encrypted_payload_b64' => base64_encode('ENCRYPTED_BYTES_TO_WIPE'),
            'wrapped_key_b64' => base64_encode('WRAPPED_KEY'),
            'encryption_iv_b64' => base64_encode('123456789012'),
            'photo_sha256' => hash('sha256', 'wipe-me'),
        ])->assertStatus(201);

        $purgeRes = $this->postJson('/api/attendance/purge-now');
        $purgeRes->assertOk()
            ->assertJsonPath('deleted_files', 1)
            ->assertJsonPath('state.summary.total_attempts', 0);

        $this->assertSame(0, Attendance::query()->count());
    }

    public function test_server_completely_ignores_tampered_client_clock_and_injected_server_timestamp(): void
    {
        $frozenNow = CarbonImmutable::create(2026, 11, 21, 9, 45, 0, 'Asia/Makassar');
        CarbonImmutable::setTestNow($frozenNow);

        $this->get('/')->assertOk();

        $spoofedClientTime = $frozenNow->subHours(2)->toIso8601String();

        $response = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Ayu Lestari',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
            'client_reported_time' => $spoofedClientTime,
            'client_clock_offset_minutes' => -120,
            'server_timestamp' => '2026-11-21 07:45:00',
        ]);

        $response->assertStatus(201)
            ->assertJsonPath('evaluation.server_timestamp', '2026-11-21 09:45:00')
            ->assertJsonPath('evaluation.client_time_ignored', true)
            ->assertJsonPath('evaluation.clock_tamper_detected', true)
            ->assertJsonPath('evaluation.clock_skew_seconds', -7200);
    }

    public function test_out_of_bounds_coordinates_are_rejected_with_422_and_not_persisted(): void
    {
        $this->get('/')->assertOk();
        $beforeCount = Attendance::query()->count();

        $response = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Penguji Invalid',
            'latitude' => 95.1234567,
            'longitude' => 210.5000000,
        ]);

        $response->assertStatus(422)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('code', 'VALIDATION_REJECTED')
            ->assertJsonStructure(['errors' => ['latitude', 'longitude']]);

        $this->assertSame($beforeCount, Attendance::query()->count());
    }

    public function test_two_zero_auth_sandbox_visitors_are_isolated_by_session_token(): void
    {
        $this->withSession(['attendance_sandbox_token' => 'SBX-AAAA'])
            ->get('/')
            ->assertOk();

        $this->withSession(['attendance_sandbox_token' => 'SBX-AAAA'])
            ->postJson('/api/attendance/check-in', [
                'employee_name' => 'Pengunjung A',
                'latitude' => -5.1475696,
                'longitude' => 119.4328267,
            ])
            ->assertStatus(201);

        $stateB = $this->withSession(['attendance_sandbox_token' => 'SBX-BBBB'])
            ->getJson('/api/attendance/state');

        $stateB->assertOk()
            ->assertJsonPath('state.sandbox_token', 'SBX-BBBB')
            ->assertJsonPath('state.summary.total_attempts', 4);

        $this->withSession(['attendance_sandbox_token' => 'SBX-BBBB'])
            ->postJson('/api/attendance/purge-now')
            ->assertOk();

        $this->assertDatabaseHas('attendances', [
            'sandbox_token' => 'SBX-AAAA',
            'employee_name' => 'Pengunjung A',
        ]);
    }

    public function test_daily_quota_blocks_second_valid_check_in_on_same_day_with_409(): void
    {
        $this->get('/')->assertOk();

        // First valid check-in succeeds (HTTP 201)
        $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Mukrim',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
        ])->assertStatus(201);

        $countAfterFirst = Attendance::query()->count();

        // Second valid check-in (even with different casing) MUST be blocked with HTTP 409
        $second = $this->postJson('/api/attendance/check-in', [
            'employee_name' => '  mukrim  ',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
        ]);

        $second->assertStatus(409)
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('code', 'ALREADY_CHECKED_IN_TODAY');

        $this->assertSame($countAfterFirst, Attendance::query()->count());
    }

    public function test_daily_quota_limits_rejected_attempts_to_two_and_advises_hrd_on_third(): void
    {
        $this->get('/')->assertOk();

        // 1st invalid attempt -> recorded (HTTP 422)
        $first = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Karyawan Uji',
            'latitude' => -5.1467108,
            'longitude' => 119.4336890,
        ]);
        $first->assertStatus(422)
            ->assertJsonPath('evaluation.rejected_today_count', 1)
            ->assertJsonPath('evaluation.remaining_rejected_quota', 1);

        // 2nd invalid attempt -> recorded (HTTP 422) with warning to meet requirements or contact HRD
        $second = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Karyawan Uji',
            'latitude' => -5.1467108,
            'longitude' => 119.4336890,
        ]);
        $second->assertStatus(422)
            ->assertJsonPath('evaluation.rejected_today_count', 2)
            ->assertJsonPath('evaluation.remaining_rejected_quota', 0)
            ->assertJsonPath('needs_hrd_contact', true);

        $countAfterTwo = Attendance::query()->count();

        // 3rd invalid attempt -> blocked as spam (HTTP 429) without inserting a 3rd spam row
        $third = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Karyawan Uji',
            'latitude' => -5.1467108,
            'longitude' => 119.4336890,
        ]);
        $third->assertStatus(429)
            ->assertJsonPath('code', 'REJECTED_LIMIT_REACHED')
            ->assertJsonPath('needs_hrd_contact', true);
        $this->assertStringContainsString('Bagian Kepegawaian', (string) $third->json('message'));
        $this->assertSame($countAfterTwo, Attendance::query()->count());

        // If employee now satisfies office radius (15m), they CAN still complete their 1 VALID check-in!
        $validAfterFix = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Karyawan Uji',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
        ]);
        $validAfterFix->assertStatus(201)
            ->assertJsonPath('evaluation.status', 'VALID');
    }
}
