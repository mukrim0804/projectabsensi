<?php

namespace Tests\Feature;

use App\Services\EphemeralVaultService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Tests\TestCase;

class HealthAndLoggingTest extends TestCase
{
    use RefreshDatabase;

    private string $tempLogFile;

    protected function setUp(): void
    {
        parent::setUp();

        $this->tempLogFile = storage_path('logs/test-attendance-security-'.uniqid('', true).'.jsonl');
        config()->set('logging.channels.attendance_json.handler_with.stream', $this->tempLogFile);
        Log::forgetChannel('attendance_json');
    }

    protected function tearDown(): void
    {
        Log::forgetChannel('attendance_json');

        if (is_file($this->tempLogFile)) {
            @unlink($this->tempLogFile);
        }

        $vault = app(EphemeralVaultService::class);
        foreach (glob($vault->baseDir().DIRECTORY_SEPARATOR.'SBX-*', GLOB_ONLYDIR) ?: [] as $dir) {
            $vault->purgeSandboxDirectory(basename($dir));
        }

        parent::tearDown();
    }

    public function test_health_endpoint_returns_200_with_database_check_metrics(): void
    {
        $response = $this->getJson('/api/health');

        $response->assertOk()
            ->assertJsonStructure([
                'status',
                'timestamp',
                'checks' => [
                    'database' => ['ok', 'latency_ms'],
                ],
            ])
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database.ok', true);

        $this->assertIsNumeric($response->json('checks.database.latency_ms'));
        $this->assertGreaterThanOrEqual(0.0, (float) $response->json('checks.database.latency_ms'));
    }

    public function test_health_endpoint_returns_503_when_database_check_fails(): void
    {
        DB::partialMock()
            ->shouldReceive('select')
            ->once()
            ->with('SELECT 1')
            ->andThrow(new RuntimeException('Simulated database outage'));

        $response = $this->getJson('/api/health');

        $response->assertStatus(503)
            ->assertJsonPath('status', 'degraded')
            ->assertJsonPath('checks.database.ok', false);

        $this->assertIsNumeric($response->json('checks.database.latency_ms'));
    }

    public function test_structured_json_channel_logs_checkin_and_perimeter_violation_without_pii_or_e2ee_leaks(): void
    {
        $this->get('/')->assertOk();

        $secretName = 'Siti Secret Employee';
        $secretCipher = base64_encode('TOP_SECRET_E2EE_CIPHERTEXT_PAYLOAD');
        $secretWrappedKey = base64_encode('TOP_SECRET_WRAPPED_AES_KEY');
        $secretIv = base64_encode('123456789012');

        // 1. Valid check-in with E2EE payload
        $this->postJson('/api/attendance/check-in', [
            'employee_name' => $secretName,
            'latitude' => -5.1475696,
            'longitude' => 119.4328267,
            'gps_source' => 'REALTIME_GPS',
            'photo_source' => 'LIVE_CAMERA',
            'encrypted_payload_b64' => $secretCipher,
            'wrapped_key_b64' => $secretWrappedKey,
            'encryption_iv_b64' => $secretIv,
            'photo_sha256' => hash('sha256', 'secret-photo'),
        ])->assertStatus(201);

        // 2. Perimeter violation (> 100m)
        $this->postJson('/api/attendance/check-in', [
            'employee_name' => 'Outside Perimeter Tester',
            'latitude' => -5.1467108,
            'longitude' => 119.4336890,
            'gps_source' => 'REALTIME_GPS',
        ])->assertStatus(422);

        $this->assertFileExists($this->tempLogFile);
        $rawLog = (string) file_get_contents($this->tempLogFile);
        $lines = array_values(array_filter(array_map('trim', explode("\n", $rawLog))));

        $this->assertCount(2, $lines);

        $first = json_decode($lines[0], true, 512, JSON_THROW_ON_ERROR);
        $second = json_decode($lines[1], true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('checkin.valid', $first['message']);
        $this->assertSame('VALID', $first['context']['status']);
        $this->assertTrue($first['context']['photo_encrypted_e2ee']);
        $this->assertSame(12, strlen((string) $first['context']['employee_hash']));

        $this->assertSame('checkin.perimeter_violation', $second['message']);
        $this->assertSame('REJECTED', $second['context']['status']);
        $this->assertGreaterThan(100.0, (float) $second['context']['distance_meters']);

        // Strict PII & E2EE redaction assertions
        $this->assertStringNotContainsString($secretName, $rawLog);
        $this->assertStringNotContainsString('Outside Perimeter Tester', $rawLog);
        $this->assertStringNotContainsString($secretCipher, $rawLog);
        $this->assertStringNotContainsString($secretWrappedKey, $rawLog);
        $this->assertStringNotContainsString($secretIv, $rawLog);
    }
}
