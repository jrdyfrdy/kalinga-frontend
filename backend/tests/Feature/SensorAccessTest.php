<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\Vital;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Health readings used to be open to anyone. Now only our device adds them, and only care staff read them. */
class SensorAccessTest extends TestCase
{
    use RefreshDatabase;

    private const KEY = 'test-edge-key';

    protected function setUp(): void
    {
        parent::setUp();
        config(['services.edge.key' => self::KEY]);

        // No migration creates this table.
        if (!Schema::hasTable('vitals')) {
            Schema::create('vitals', function (Blueprint $table) {
                $table->id();
                $table->string('user_uuid');
                $table->decimal('heart_rate')->nullable();
                $table->string('blood_pressure')->nullable();
                $table->decimal('temperature')->nullable();
                $table->decimal('respiratory_rate')->nullable();
                $table->decimal('oxygen_saturation')->nullable();
                $table->text('notes')->nullable();
                $table->timestamps();
            });
        }
    }

    private function loginAs(string $role): void
    {
        $this->actingAs(User::factory()->create(['role' => $role, 'is_active' => true]), 'sanctum');
    }

    private function send(array $headers = [])
    {
        return $this->postJson('/api/sensor/vitals', [
            'user_uuid' => 'patient-1',
            'heart_rate' => 82,
            'oxygen_saturation' => 97,
            'temperature' => 36.8,
        ], $headers);
    }

    public function test_the_device_can_add_a_reading_with_its_key(): void
    {
        $this->send(['X-Edge-Key' => self::KEY])->assertCreated()->assertJsonPath('data.user_uuid', 'patient-1');

        $this->assertSame(1, Vital::count());
    }

    #[DataProvider('wrongKeys')]
    public function test_a_reading_without_the_right_key_is_refused(array $headers): void
    {
        $this->send($headers)->assertUnauthorized();

        $this->assertSame(0, Vital::count());
    }

    public static function wrongKeys(): array
    {
        return ['no key' => [[]], 'empty key' => [['X-Edge-Key' => '']], 'wrong key' => [['X-Edge-Key' => 'guess']]];
    }

    #[DataProvider('unsetKeys')]
    public function test_every_reading_is_refused_while_the_server_has_no_key(?string $key): void
    {
        config(['services.edge.key' => $key]);

        $this->send()->assertUnauthorized();
        $this->send(['X-Edge-Key' => ''])->assertUnauthorized();
        $this->assertSame(0, Vital::count());
    }

    public static function unsetKeys(): array
    {
        return ['missing' => [null], 'blank' => ['']];
    }

    #[DataProvider('protectedRoutes')]
    public function test_only_admins_and_responders_use_the_readings_and_the_simulator(string $method, string $path): void
    {
        $this->json($method, $path)->assertUnauthorized();
        // The device's key only lets it add readings.
        $this->json($method, $path, [], ['X-Edge-Key' => self::KEY])->assertUnauthorized();

        foreach (['patient', 'logistics'] as $role) {
            $this->loginAs($role);
            $this->json($method, $path)->assertForbidden();
        }

        foreach (['admin', 'responder'] as $role) {
            $this->loginAs($role);
            $this->json($method, $path)->assertSuccessful();
        }
    }

    public static function protectedRoutes(): array
    {
        return [
            'latest' => ['GET', '/api/sensor/vitals/latest'],
            'history' => ['GET', '/api/sensor/vitals/history'],
            'summary' => ['GET', '/api/sensor/vitals/summary'],
            'device status' => ['GET', '/api/sensor/status'],
            'scenarios' => ['GET', '/api/simulator/scenarios'],
            'simulate' => ['POST', '/api/simulator/start'],
            'preview' => ['POST', '/api/simulator/stream'],
            'clean up' => ['DELETE', '/api/simulator/cleanup'],
        ];
    }
}
