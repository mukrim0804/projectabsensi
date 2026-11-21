<?php

namespace Tests\Feature;

use App\Models\Attendance;
use App\Models\OfficeLocation;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class AttendanceAntiFraudTest extends TestCase
{
    use RefreshDatabase;

    public function test_homepage_auto_seeds_zero_auth_sandbox_without_login(): void
    {
        $response = $this->get('/');

        $response->assertOk();
        $response->assertSee('GeoField Perimeter');
        $response->assertSee('Dalam Kantor');
        $response->assertSee('Luar Radius');
        $response->assertSee('Luar Kota');
        $response->assertSee('System Log');

        $this->assertSame(1, OfficeLocation::query()->count());
        $this->assertSame(4, Attendance::query()->count());
    }

    public function test_check_in_within_office_radius_returns_201_valid_with_server_timestamp(): void
    {
        $frozenNow = CarbonImmutable::create(2026, 11, 21, 8, 15, 30, 'Asia/Makassar');
        CarbonImmutable::setTestNow($frozenNow);

        try {
            $this->get('/')->assertOk();

            $response = $this->postJson('/api/attendance/check-in', [
                'employee_name' => 'Raka Mahendra',
                'latitude' => -5.1475696,
                'longitude' => 119.4328267,
                'location_label' => 'Dalam Kantor (15m)',
            ]);

            $response->assertStatus(201)
                ->assertHeader('X-Attendance-Status', 'VALID')
                ->assertJsonPath('accepted', true)
                ->assertJsonPath('evaluation.status', 'VALID')
                ->assertJsonPath('evaluation.server_timestamp', '2026-11-21 08:15:30')
                ->assertJsonPath('evaluation.client_time_ignored', true);

            $distance = (float) $response->json('evaluation.distance_meters');
            $this->assertLessThanOrEqual(100.0, $distance);
            $this->assertGreaterThan(10.0, $distance);

            $this->assertDatabaseHas('attendances', [
                'employee_name' => 'Raka Mahendra',
                'status' => Attendance::STATUS_VALID,
                'server_timestamp' => '2026-11-21 08:15:30',
            ]);
        } finally {
            CarbonImmutable::setTestNow();
        }
    }

    public function test_check_in_outside_radius_returns_422_and_persists_rejected_audit_trail(): void
    {
        $this->get('/')->assertOk();
        $beforeCount = Attendance::query()->count();

        $response = $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Budi Santoso',
            'latitude' => -5.1467108,
            'longitude' => 119.4336890,
            'location_label' => 'Luar Radius (150m)',
        ]);

        $response->assertStatus(422)
            ->assertHeader('X-Attendance-Status', 'REJECTED')
            ->assertJsonPath('accepted', false)
            ->assertJsonPath('evaluation.status', 'REJECTED');

        $this->assertGreaterThan(100.0, (float) $response->json('evaluation.distance_meters'));
        $this->assertGreaterThan(45.0, (float) $response->json('evaluation.excess_meters'));

        // Critical security requirement: rejected attempt MUST still be stored as audit trail
        $this->assertSame($beforeCount + 1, Attendance::query()->count());
        $this->assertDatabaseHas('attendances', [
            'employee_name' => 'Budi Santoso',
            'status' => Attendance::STATUS_REJECTED,
            'location_label' => 'Luar Radius (150m)',
        ]);
    }

    public function test_server_completely_ignores_tampered_client_clock_and_injected_server_timestamp(): void
    {
        $frozenNow = CarbonImmutable::create(2026, 11, 21, 9, 45, 0, 'Asia/Makassar');
        CarbonImmutable::setTestNow($frozenNow);

        try {
            $this->get('/')->assertOk();

            // Client attempts to spoof clock back by 2 hours AND inject server_timestamp
            $spoofedClientTime = $frozenNow->subHours(2)->toIso8601String();

            $response = $this->postJson('/api/attendance/check-in', [
                'employee_name' => 'Ayu Lestari',
                'latitude' => -5.1475696,
                'longitude' => 119.4328267,
                'location_label' => 'Dalam Kantor (15m)',
                'client_reported_time' => $spoofedClientTime,
                'client_clock_offset_minutes' => -120,
                'server_timestamp' => '2026-11-21 07:45:00',
            ]);

            $response->assertStatus(201)
                ->assertJsonPath('evaluation.server_timestamp', '2026-11-21 09:45:00')
                ->assertJsonPath('evaluation.client_time_ignored', true)
                ->assertJsonPath('evaluation.clock_tamper_detected', true)
                ->assertJsonPath('evaluation.clock_skew_seconds', -7200);

            $this->assertDatabaseHas('attendances', [
                'employee_name' => 'Ayu Lestari',
                'server_timestamp' => '2026-11-21 09:45:00',
                'clock_skew_seconds' => -7200,
                'status' => Attendance::STATUS_VALID,
            ]);
        } finally {
            CarbonImmutable::setTestNow();
        }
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

    public function test_server_time_endpoint_returns_authoritative_clock_payload(): void
    {
        $response = $this->getJson('/api/attendance/server-time');

        $response->assertOk()
            ->assertHeader('X-Server-Authority-Time')
            ->assertJsonStructure([
                'clock' => [
                    'server_iso',
                    'server_datetime',
                    'server_time',
                    'server_epoch_ms',
                    'timezone',
                    'timezone_label',
                ],
                'latency_ms',
                'trace',
            ]);
    }

    public function test_reset_endpoint_restores_initial_baseline_data_for_current_sandbox(): void
    {
        $this->get('/')->assertOk();

        // Add two custom records
        $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Tambahan Valid',
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
        ])->assertStatus(201);

        $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Tambahan Luar Kota',
            'latitude' => -5.1158695,
            'longitude' => 119.4646553,
        ])->assertStatus(422);

        $this->assertSame(6, Attendance::query()->count());

        // Reset sandbox
        $resetResponse = $this->postJson('/api/attendance/reset');
        $resetResponse->assertOk()
            ->assertJsonPath('state.summary.total_attempts', 4);

        $this->assertSame(4, Attendance::query()->count());
        $this->assertDatabaseMissing('attendances', ['employee_name' => 'Tambahan Valid']);
        $this->assertDatabaseMissing('attendances', ['employee_name' => 'Tambahan Luar Kota']);
    }

    public function test_two_zero_auth_sandbox_visitors_are_isolated_by_session_token(): void
    {
        // Visitor A gets their own token and creates a record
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

        // Visitor B gets a separate token and sees only their own 4 seeded rows
        $stateB = $this->withSession(['attendance_sandbox_token' => 'SBX-BBBB'])
            ->getJson('/api/attendance/state');

        $stateB->assertOk()
            ->assertJsonPath('state.sandbox_token', 'SBX-BBBB')
            ->assertJsonPath('state.summary.total_attempts', 4);

        // Resetting Visitor B does NOT erase Visitor A's record
        $this->withSession(['attendance_sandbox_token' => 'SBX-BBBB'])
            ->postJson('/api/attendance/reset')
            ->assertOk();

        $this->assertDatabaseHas('attendances', [
            'sandbox_token' => 'SBX-AAAA',
            'employee_name' => 'Pengunjung A',
        ]);
    }
}
