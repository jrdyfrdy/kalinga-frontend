<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Facades\Event;

/** POST and DELETE /api/incidents/{incident}/support */
class SupportRequestTest extends DispatchTestCase
{
    private function ask(User $user, Incident $incident, int $responders = 1, ?string $note = null)
    {
        return $this->as($user)->postJson("/api/incidents/{$incident->id}/support", [
            'responders' => $responders,
            'note' => $note,
        ]);
    }

    /** @return array{0: Incident, 1: User} */
    private function handled(string $stage = 'on_scene'): array
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => $stage, 'assigned_responder_id' => $responder->id]);
        $this->assigned($incident, $responder, $stage);

        return [$incident, $responder];
    }

    public function test_asking_for_support_keeps_the_stage_and_asks_more_responders(): void
    {
        [$incident, $responder] = $this->handled();
        $others = [$this->responder(), $this->responder(), $this->responder()];

        $this->ask($responder, $incident, 2, 'Two patients')->assertOk()
            ->assertJsonPath('status', 'on_scene')
            ->assertJsonPath('support.needed', 2)
            ->assertJsonPath('support.note', 'Two patients');

        $this->assertAssignment($incident, $responder, 'on_scene');
        $this->assertSame(2, $incident->offers()->where('status', 'pending')->count());
        $this->assertDatabaseHas('incident_status_updates', [
            'incident_id' => $incident->id,
            'status' => 'on_scene',
            'notes' => 'Asked for 2 more responders: Two patients',
        ]);

        // Whoever is asked can see that it is backup, and why.
        $this->as($others[0])->postJson('/api/presence/heartbeat')
            ->assertJsonPath('offer.incident.support.note', 'Two patients');
    }

    public function test_the_request_ends_when_enough_people_have_joined(): void
    {
        [$incident, $responder] = $this->handled();
        $backup = $this->responder();
        $this->ask($responder, $incident)->assertOk();

        $offer = $incident->offers()->sole();
        $this->as($backup)->postJson("/api/offers/{$offer->id}/accept")->assertOk()
            ->assertJsonPath('incident.support', null)
            ->assertJsonPath('incident.status', 'on_scene')
            ->assertJsonPath('incident.responders_assigned', 2);
    }

    public function test_it_works_while_the_patient_is_being_transported(): void
    {
        [$incident, $responder] = $this->handled('transporting');
        $backup = $this->responder();

        $this->ask($responder, $incident)->assertOk()->assertJsonPath('status', 'transporting');

        $this->assertSame($backup->id, $incident->offers()->sole()->responder_id);
    }

    /** Someone else asked for at the start is no use at the scene once the patient has left it. */
    public function test_leaving_for_the_hospital_ends_the_search_unless_support_was_asked_for(): void
    {
        [$incident, $responder] = $this->handled();
        $incident->update(['responders_required' => 2]);
        $this->responder();
        $this->as($responder)->postJson('/api/presence/heartbeat');
        $this->assertSame('pending', $incident->offers()->sole()->status);

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/status", ['status' => 'transporting'])
            ->assertOk()->assertJsonPath('support', null);

        $this->assertSame('cancelled', $incident->offers()->sole()->status);
    }

    public function test_admins_are_told_when_nobody_is_free_to_help(): void
    {
        [$incident, $responder] = $this->handled();
        $admin = $this->user('admin');

        $this->ask($responder, $incident)->assertOk()->assertJsonPath('needs_dispatcher', true);

        $this->as($admin)->getJson("/api/incidents/{$incident->id}")
            ->assertJsonPath('needs_dispatcher', true)
            ->assertJsonPath('status', 'on_scene');
        $alert = $incident->statusUpdates()->whereNull('user_id')->sole();
        $this->assertSame('Nobody else is free right now. Admins have been alerted.', $alert->notes);
        Event::assertDispatched(IncidentUpdated::class, fn ($event) => $event->broadcastWith()['incident']['needs_dispatcher']);

        // Someone comes on duty, is asked, and joins.
        $backup = $this->responder();
        $this->as($backup)->postJson('/api/presence/heartbeat')->assertJsonPath('offer.incident.id', $incident->id);
        $this->as($admin)->getJson("/api/incidents/{$incident->id}")->assertJsonPath('needs_dispatcher', false);
        $this->as($backup)->postJson('/api/offers/'.$incident->offers()->sole()->id.'/accept')->assertOk();
        $this->as($admin)->getJson("/api/incidents/{$incident->id}")->assertJsonPath('needs_dispatcher', false);
    }

    public function test_an_admin_can_choose_who_helps(): void
    {
        [$incident, $responder] = $this->handled();
        $this->ask($responder, $incident)->assertOk();
        $backup = $this->responder();

        $this->as($this->user('admin'))
            ->postJson("/api/incidents/{$incident->id}/assign", ['responder_id' => $backup->id])
            ->assertOk()->assertJsonPath('offer.responder.id', $backup->id);
    }

    public function test_the_request_can_be_taken_back(): void
    {
        [$incident, $responder] = $this->handled();
        $this->responder();
        $this->ask($responder, $incident, 3)->assertOk();

        $this->deleteJson("/api/incidents/{$incident->id}/support")->assertOk()
            ->assertJsonPath('support', null)
            ->assertJsonPath('responders_required', 1);

        $this->assertSame('cancelled', $incident->offers()->sole()->status);
    }

    public function test_asking_again_replaces_the_number(): void
    {
        [$incident, $responder] = $this->handled();

        $this->ask($responder, $incident, 3)->assertJsonPath('support.needed', 3);
        $this->ask($responder, $incident, 1)->assertJsonPath('support.needed', 1);
    }

    public function test_only_people_on_the_incident_and_admins_can_ask(): void
    {
        [$incident] = $this->handled();

        $this->ask($this->responder(), $incident)->assertForbidden();
        $this->ask($this->user('logistics'), $incident)->assertForbidden();
        $this->ask($this->user('patient'), $incident)->assertForbidden();
        $this->deleteJson("/api/incidents/{$incident->id}/support")->assertForbidden();
        $this->ask($this->user('admin'), $incident)->assertOk();
    }

    public function test_it_needs_an_open_incident_with_someone_on_it_and_a_sensible_number(): void
    {
        $admin = $this->user('admin');
        $this->ask($admin, $this->incident())->assertConflict();
        $this->ask($admin, $this->incident(['status' => 'resolved']))->assertConflict();

        [$incident, $responder] = $this->handled();
        $this->ask($responder, $incident, 0)->assertUnprocessable();
        $this->ask($responder, $incident, 11)->assertUnprocessable();
    }

    public function test_a_filled_request_is_forgotten_when_somebody_leaves_later(): void
    {
        [$incident, $responder] = $this->handled();
        $backup = $this->responder();
        $this->ask($responder, $incident, 1, 'More patients')->assertOk();
        $this->as($backup)->postJson("/api/offers/{$incident->offers()->sole()->id}/accept")->assertOk();

        $this->as($backup)->postJson("/api/incidents/{$incident->id}/withdraw", ['reason' => 'flat tyre'])->assertOk();

        $this->assertSame("Replaces {$backup->name}, who left: flat tyre", $incident->fresh()->support_note);
    }
}
