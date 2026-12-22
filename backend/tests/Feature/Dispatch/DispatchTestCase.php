<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Events\MessageSent;
use App\Events\OfferChanged;
use App\Models\Allocation;
use App\Models\Asset;
use App\Models\Hospital;
use App\Models\Incident;
use App\Models\IncidentResponderAssignment;
use App\Models\Request as SupplyRequest;
use App\Models\Responder;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * These tests record how dispatch behaves today, including behaviour we plan to change.
 * A test marked "KNOWN GAP" describes a defect: when the fix lands, change the test with it.
 */
abstract class DispatchTestCase extends TestCase
{
    use RefreshDatabase;

    /** Manila City Hall. Incidents happen here unless a test says otherwise. */
    protected const SCENE = '14.589800,120.981600';

    protected function setUp(): void
    {
        parent::setUp();

        Http::preventStrayRequests();
        Event::fake([IncidentUpdated::class, MessageSent::class, OfferChanged::class]);
    }

    protected function user(string $role, array $attributes = []): User
    {
        return User::factory()->create(['role' => $role, 'is_active' => true, ...$attributes]);
    }

    /** An online responder who is free to be sent. */
    protected function responder(array $attributes = [], string $dutyStatus = 'On Duty'): User
    {
        $user = $this->user('responder', $attributes);

        Responder::create([
            'responder_code' => 'RSP-'.$user->id,
            'user_id' => $user->id,
            'full_name' => $user->name,
            'contact_number' => '09170000000',
            'handling_capabilities' => [],
            'status' => $dutyStatus,
            'created_by' => $user->id,
        ]);

        $this->bringOnline($user);

        return $user;
    }

    protected function bringOnline(User $user): void
    {
        Cache::put(User::presenceCacheKey($user->id), now()->timestamp, now()->addSeconds(90));
    }

    protected function takeOffline(User $user): void
    {
        Cache::forget(User::presenceCacheKey($user->id));
    }

    protected function incident(array $attributes = []): Incident
    {
        return Incident::create([
            'type' => 'Emergency SOS',
            'location' => 'Manila City Hall',
            'latlng' => self::SCENE,
            'description' => 'Test incident',
            'status' => Incident::STATUS_REPORTED,
            'responders_required' => 1,
            ...$attributes,
        ]);
    }

    protected function assigned(
        Incident $incident,
        User $responder,
        string $status = IncidentResponderAssignment::STATUS_ASSIGNED
    ): IncidentResponderAssignment {
        return $incident->assignments()->create([
            'responder_id' => $responder->id,
            'status' => $status,
            'assigned_at' => now(),
        ]);
    }

    /** A supply delivery this responder has been sent on and has not finished. */
    protected function delivery(User $responder): Allocation
    {
        $staff = $this->user('logistics');
        $hospital = Hospital::create(['name' => 'Manila General']);
        $request = SupplyRequest::create([
            'hospital_id' => $hospital->id,
            'resource_name' => 'Oxygen tank',
            'quantity' => 5,
            'urgency_level' => 'High',
            'handling_class' => 'General',
            'status' => 'allocated',
            'created_by' => $staff->id,
        ]);
        $delivery = Allocation::create([
            'request_id' => $request->id,
            'source_hospital_id' => $hospital->id,
            'destination_hospital_id' => $hospital->id,
            'resource_type' => 'Oxygen tank',
            'quantity' => 5,
            'handling_class' => 'General',
            'status' => 'logistics_assigned',
            'created_by' => $staff->id,
        ]);
        $delivery->allocationVehicles()->create([
            'asset_id' => Asset::create([
                'asset_code' => 'AST-'.$request->id,
                'type' => 'Van',
                'category' => 'Transport',
                'status' => 'Operational',
                'capabilities' => ['general'],
                'created_by' => $staff->id,
            ])->id,
            'responder_id' => $responder->responder->id,
            'assigned_by' => $staff->id,
            'assigned_at' => now(),
        ]);

        return $delivery;
    }

    protected function as(User $user): static
    {
        return $this->actingAs($user, 'sanctum');
    }

    protected function assertAssignment(Incident $incident, User $responder, string $status): void
    {
        $this->assertDatabaseHas('incident_responder_assignments', [
            'incident_id' => $incident->id,
            'responder_id' => $responder->id,
            'status' => $status,
        ]);
    }

    protected function assertNotAssigned(Incident $incident, User $responder): void
    {
        $this->assertDatabaseMissing('incident_responder_assignments', [
            'incident_id' => $incident->id,
            'responder_id' => $responder->id,
        ]);
    }
}
