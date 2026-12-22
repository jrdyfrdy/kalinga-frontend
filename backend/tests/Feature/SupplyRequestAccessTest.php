<?php

namespace Tests\Feature;

use App\Events\LogisticsStatusUpdated;
use App\Models\Hospital;
use App\Models\Request as SupplyRequest;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

/** Changing a supply request used to work without logging in. */
class SupplyRequestAccessTest extends TestCase
{
    use RefreshDatabase;

    private function loginAs(string $role): User
    {
        $user = User::factory()->create(['role' => $role, 'is_active' => true]);
        $this->actingAs($user, 'sanctum');

        return $user;
    }

    private function supplyRequest(): SupplyRequest
    {
        Event::fake([LogisticsStatusUpdated::class]);

        return SupplyRequest::create([
            'hospital_id' => Hospital::create(['name' => 'Manila General'])->id,
            'resource_name' => 'Oxygen tank',
            'quantity' => 5,
            'urgency_level' => 'High',
            'handling_class' => 'General',
            'reason' => 'Running low',
            'status' => 'allocated',
            'created_by' => User::factory()->create(['role' => 'logistics'])->id,
        ]);
    }

    public function test_changing_a_supply_request_requires_login(): void
    {
        $supplyRequest = $this->supplyRequest();

        $this->patchJson("/api/logistics/requests/{$supplyRequest->id}/status", ['status' => 'verified'])
            ->assertUnauthorized();

        $this->assertSame('allocated', $supplyRequest->refresh()->status);
    }

    #[DataProvider('peopleOutsideLogistics')]
    public function test_people_outside_logistics_cannot_change_a_supply_request(string $role): void
    {
        $supplyRequest = $this->supplyRequest();
        $this->loginAs($role);

        $this->patchJson("/api/logistics/requests/{$supplyRequest->id}/status", ['status' => 'verified'])
            ->assertForbidden();

        $this->assertSame('allocated', $supplyRequest->refresh()->status);
    }

    public static function peopleOutsideLogistics(): array
    {
        return ['patient' => ['patient'], 'responder' => ['responder']];
    }

    #[DataProvider('logisticsStaff')]
    public function test_logistics_staff_can_change_a_supply_request(string $role): void
    {
        $supplyRequest = $this->supplyRequest();
        $this->loginAs($role);

        $this->patchJson("/api/logistics/requests/{$supplyRequest->id}/status", ['status' => 'in_transit'])
            ->assertOk();

        $this->assertSame('in_transit', $supplyRequest->refresh()->status);
    }

    public static function logisticsStaff(): array
    {
        return ['admin' => ['admin'], 'logistics' => ['logistics']];
    }

    public function test_the_hourly_job_can_still_verify_old_deliveries(): void
    {
        $supplyRequest = $this->supplyRequest();
        SupplyRequest::whereKey($supplyRequest->id)
            ->update(['status' => 'delivered', 'updated_at' => now()->subHours(25)]);

        $this->artisan('logistics:auto-verify')->assertSuccessful();

        $this->assertSame('verified', $supplyRequest->refresh()->status);
    }
}
