<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/** POST /api/sos: a patient calls for help without choosing who to contact. */
class SosTest extends DispatchTestCase
{
    private const LOCATION = ['latitude' => 14.5898, 'longitude' => 120.9816];

    private function sos(User $patient, array $details = self::LOCATION)
    {
        return $this->as($patient)->postJson('/api/sos', $details);
    }

    public function test_it_is_recorded_when_nobody_is_available(): void
    {
        $patient = $this->user('patient');

        $response = $this->sos($patient)->assertCreated();

        $incident = Incident::sole();
        $response->assertExactJson(['data' => [
            'incident_id' => $incident->id,
            'status' => 'reported',
            'responder' => null,
        ]]);
        $this->assertSame($patient->id, $incident->user_id);
        $this->assertSame(self::SCENE, $incident->latlng);
        $this->assertSame(1, $incident->statusUpdates()->whereNotNull('user_id')->count());
        Event::assertDispatched(IncidentUpdated::class);
    }

    #[DataProvider('incompleteDetails')]
    public function test_bad_or_missing_details_never_stop_it(array $details): void
    {
        $this->sos($this->user('patient'), $details)->assertCreated();

        $incident = Incident::sole();
        $this->assertNull($incident->latlng);
    }

    public static function incompleteDetails(): array
    {
        return [
            'nothing' => [[]],
            'only a latitude' => [['latitude' => 14.5]],
            'not numbers' => [['latitude' => 'here', 'longitude' => ['x']]],
            'off the map' => [['latitude' => 914, 'longitude' => 120]],
            'wrong types' => [['notes' => ['a'], 'triggered_at' => 'whenever', 'location_error' => 5, 'incident_type' => ['x']]],
            'very long text' => [['location_label' => str_repeat('a', 5000), 'incident_type' => str_repeat('b', 5000)]],
            'silly responder count' => [['responders_required' => 99999]],
        ];
    }

    public function test_a_repeat_updates_the_same_incident(): void
    {
        $patient = $this->user('patient');
        $this->sos($patient)->assertCreated();

        $this->sos($patient, ['latitude' => 14.676, 'longitude' => 121.0437])->assertCreated();

        $incident = Incident::sole();
        $this->assertSame('14.676000,121.043700', $incident->latlng);
        $this->assertSame(2, $incident->statusUpdates()->whereNotNull('user_id')->count());
        // Received, nobody available, then the new location.
        Event::assertDispatchedTimes(IncidentUpdated::class, 3);
    }

    public function test_an_unknown_location_is_shown_as_unknown_until_it_arrives(): void
    {
        $patient = $this->user('patient');
        $this->sos($patient, ['location_error' => 'Permission denied'])->assertCreated();

        $incident = Incident::sole();
        $this->as($this->user('admin'))->getJson("/api/incidents/{$incident->id}")
            ->assertJsonPath('location', 'Location unknown')
            ->assertJsonPath('lat', null)
            ->assertJsonPath('lng', null);

        $this->sos($patient)->assertCreated();
        $this->assertSame(self::SCENE, $incident->refresh()->latlng);
        $this->assertNotSame('Location unknown', $incident->location);
    }

    public function test_a_repeat_without_a_location_keeps_the_known_one(): void
    {
        $patient = $this->user('patient');
        $this->sos($patient)->assertCreated();

        $this->sos($patient, [])->assertCreated();

        $this->assertSame(self::SCENE, Incident::sole()->latlng);
    }

    public function test_a_repeat_reports_the_real_stage_and_responder(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder(['name' => 'Ana Cruz']);
        $incident = $this->incident(['user_id' => $patient->id, 'status' => 'en_route']);
        $this->assigned($incident, $responder, 'en_route');

        $this->sos($patient)->assertCreated()->assertExactJson(['data' => [
            'incident_id' => $incident->id,
            'status' => 'en_route',
            'responder' => ['id' => $responder->id, 'name' => 'Ana Cruz'],
        ]]);

        $this->assertAssignment($incident, $responder, 'en_route');
    }

    #[DataProvider('finalStatuses')]
    public function test_an_sos_after_a_closed_incident_starts_a_new_one(string $status): void
    {
        $patient = $this->user('patient');
        $this->incident(['user_id' => $patient->id, 'status' => $status]);

        $this->sos($patient)->assertCreated();

        $this->assertSame(2, Incident::count());
    }

    public static function finalStatuses(): array
    {
        return ['resolved' => ['resolved'], 'cancelled' => ['cancelled']];
    }

    public function test_an_incident_left_open_long_ago_does_not_swallow_a_new_sos(): void
    {
        $patient = $this->user('patient');
        $this->travel(-13)->hours();
        $old = $this->incident(['user_id' => $patient->id, 'status' => 'on_scene']);
        $this->travelBack();

        $this->sos($patient)->assertCreated()->assertJsonPath('data.status', 'reported');

        $this->assertSame(2, Incident::count());
        $this->assertSame('on_scene', $old->refresh()->status);
    }

    public function test_someone_elses_open_incident_is_not_touched(): void
    {
        $other = $this->incident(['user_id' => $this->user('patient')->id]);

        $this->sos($patient = $this->user('patient'))->assertCreated();

        $this->assertSame(0, $other->statusUpdates()->whereNotNull('user_id')->count());
        $this->assertSame(1, Incident::where('user_id', $patient->id)->count());
    }

    public function test_an_online_responder_can_then_take_it(): void
    {
        $this->sos($this->user('patient'))->assertCreated();
        $responder = $this->responder();

        $offer = $this->as($responder)->postJson('/api/presence/heartbeat')->assertOk()->json('offer.id');
        $this->postJson("/api/offers/{$offer}/accept")->assertOk();

        $this->assertAssignment(Incident::sole(), $responder, 'assigned');
    }

    public function test_only_a_logged_in_patient_can_send_one(): void
    {
        $this->postJson('/api/sos')->assertUnauthorized();
        $this->sos($this->responder())->assertForbidden();

        $this->assertSame(0, Incident::count());
    }

    public function test_the_tracker_says_the_sos_is_waiting(): void
    {
        $patient = $this->user('patient');
        $this->as($patient)->getJson('/api/rescue/active')->assertOk()->assertJsonPath('waiting_sos', null);

        $this->sos($patient)->assertCreated();

        $this->getJson('/api/rescue/active')->assertOk()
            ->assertJsonPath('has_active_rescue', false)
            ->assertJsonPath('waiting_sos.incident_id', Incident::sole()->id);
    }

    public function test_the_tracker_shows_the_newest_incident(): void
    {
        $patient = $this->user('patient');
        $this->travel(-13)->hours();
        $this->incident(['user_id' => $patient->id, 'status' => 'on_scene']);
        $this->travelBack();

        $this->sos($patient)->assertCreated();

        $this->getJson('/api/rescue/active')->assertJsonPath('has_active_rescue', false);
    }
}
