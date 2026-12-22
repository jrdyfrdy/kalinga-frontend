<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Facades\Event;

/** Admins hear about a responder who has not been in contact for 5 minutes. Nobody is taken off for it. */
class ContactTest extends DispatchTestCase
{
    private function checkIn(User $user)
    {
        return $this->as($user)->postJson('/api/presence/heartbeat')->assertOk();
    }

    /** @return array{0: Incident, 1: User, 2: User} */
    private function response(): array
    {
        $responder = $this->responder(['name' => 'Ana Cruz']);
        $incident = $this->incident();
        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")->assertOk();

        return [$incident, $responder, $this->user('admin')];
    }

    private function lost(Incident $incident, User $admin): bool
    {
        return $this->as($admin)->getJson("/api/incidents/{$incident->id}")->json('assignments.0.out_of_contact');
    }

    public function test_admins_are_alerted_once_after_five_minutes_of_silence(): void
    {
        [$incident, $responder, $admin] = $this->response();

        $this->travel(4)->minutes();
        $this->checkIn($admin);
        $this->assertFalse($this->lost($incident, $admin));

        $this->travel(61)->seconds();
        $this->checkIn($admin);
        $this->checkIn($admin);

        $this->assertTrue($this->lost($incident, $admin));
        $this->assertAssignment($incident, $responder, 'assigned');
        $this->assertSame(1, $incident->statusUpdates()
            ->where('notes', 'Ana Cruz has not been in contact for 5 minutes. Admins have been alerted.')->count());
        Event::assertDispatched(
            IncidentUpdated::class,
            fn ($event) => json_decode(json_encode($event->broadcastWith()), true)['incident']['assignments'][0]['out_of_contact']
        );
    }

    public function test_checking_in_keeps_someone_in_contact_and_ends_the_alert(): void
    {
        [$incident, $responder, $admin] = $this->response();

        $this->travel(4)->minutes();
        $this->checkIn($responder);
        $this->travel(4)->minutes();
        $this->checkIn($admin);
        $this->assertFalse($this->lost($incident, $admin));

        $this->travel(2)->minutes();
        $this->checkIn($admin);
        $this->assertTrue($this->lost($incident, $admin));

        $this->checkIn($responder);
        $this->assertFalse($this->lost($incident, $admin));
        $this->assertDatabaseHas('incident_status_updates', ['notes' => 'Ana Cruz is back in contact.']);
    }

    public function test_sharing_a_location_counts_as_contact(): void
    {
        [$incident, $responder, $admin] = $this->response();

        $this->travel(4)->minutes();
        $this->as($responder)->postJson("/api/incidents/{$incident->id}/responder-location", [
            'latitude' => 14.6,
            'longitude' => 121,
        ])->assertOk();
        $this->travel(4)->minutes();
        $this->checkIn($admin);

        $this->assertFalse($this->lost($incident, $admin));
    }

    public function test_an_admin_who_reached_them_ends_the_alert_until_they_are_silent_again(): void
    {
        [$incident, $responder, $admin] = $this->response();
        $assignment = $incident->assignments()->sole();
        $url = "/api/incidents/{$incident->id}/assignments/{$assignment->id}/contacted";
        $this->travel(6)->minutes();
        $this->checkIn($admin);

        $this->as($responder)->postJson($url)->assertForbidden();
        $this->as($admin)->postJson($url)->assertOk()->assertJsonPath('assignments.0.out_of_contact', false);
        $this->assertDatabaseHas('incident_status_updates', ['user_id' => $admin->id, 'notes' => 'Reached Ana Cruz.']);

        $this->travel(6)->minutes();
        $this->checkIn($admin);
        $this->assertTrue($this->lost($incident, $admin));
    }

    public function test_nobody_is_missed_once_their_part_is_over(): void
    {
        [$incident, $responder, $admin] = $this->response();
        $this->as($responder)->postJson("/api/incidents/{$incident->id}/status", ['status' => 'resolved'])->assertOk();

        $this->travel(10)->minutes();
        $this->checkIn($admin);

        $this->assertFalse($this->lost($incident, $admin));
    }

    /** Some old incidents were never closed. */
    public function test_an_incident_left_open_long_ago_raises_no_alert(): void
    {
        [$incident, , $admin] = $this->response();

        $this->travel(13)->hours();
        $this->checkIn($admin);

        $this->assertFalse($this->lost($incident, $admin));
    }
}
