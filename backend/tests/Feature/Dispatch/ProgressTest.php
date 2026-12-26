<?php

namespace Tests\Feature\Dispatch;

use App\Models\Incident;
use App\Models\User;

/** Several responders on one incident: each has their own progress, and the stage is the furthest of them. */
class ProgressTest extends DispatchTestCase
{
    private function move(User $user, Incident $incident, string $status, array $extra = [])
    {
        return $this->as($user)->postJson("/api/incidents/{$incident->id}/status", ['status' => $status, ...$extra]);
    }

    private function finish(User $user, Incident $incident)
    {
        return $this->as($user)->postJson("/api/incidents/{$incident->id}/finish");
    }

    /** @return array{0: Incident, 1: User, 2: User} */
    private function pair(string $first, string $second): array
    {
        $lead = $this->responder();
        $backup = $this->responder();
        $stage = $first === 'assigned' ? 'acknowledged' : $first;
        $incident = $this->incident([
            'status' => $stage,
            'responders_required' => 2,
            'assigned_responder_id' => $lead->id,
        ]);
        $this->assigned($incident, $lead, $first);
        $this->assigned($incident, $backup, $second);

        return [$incident, $lead, $backup];
    }

    public function test_someone_behind_does_not_pull_the_incident_back(): void
    {
        [$incident, $lead, $backup] = $this->pair('on_scene', 'assigned');

        $this->move($backup, $incident, 'en_route')->assertOk()->assertJsonPath('status', 'on_scene');

        $this->assertAssignment($incident, $lead, 'on_scene');
        $this->assertAssignment($incident, $backup, 'en_route');
        // The timeline says what that person did, not where the incident is.
        $this->assertDatabaseHas('incident_status_updates', ['user_id' => $backup->id, 'status' => 'en_route']);
    }

    public function test_the_incident_moves_with_whoever_is_furthest(): void
    {
        [$incident, $lead, $backup] = $this->pair('on_scene', 'on_scene');

        $this->move($backup, $incident, 'transporting')->assertOk()->assertJsonPath('status', 'transporting');
        $this->assertAssignment($incident, $lead, 'on_scene');
        $this->assertAssignment($incident, $backup, 'transporting');

        // A mistaken tap is put right.
        $this->move($backup, $incident, 'on_scene')->assertOk()->assertJsonPath('status', 'on_scene');
    }

    public function test_going_back_is_counted_from_their_own_progress(): void
    {
        [$incident, , $backup] = $this->pair('transporting', 'on_scene');

        $this->move($backup, $incident, 'en_route')->assertOk()->assertJsonPath('status', 'transporting');
        $this->move($backup, $incident, 'transporting')->assertOk();
        $this->move($backup, $incident, 'en_route')->assertConflict();
    }

    public function test_an_admin_moves_the_incident_and_the_responders_follow(): void
    {
        [$incident, $lead, $backup] = $this->pair('on_scene', 'en_route');
        $admin = $this->user('admin');

        $this->move($admin, $incident, 'transporting')->assertOk()->assertJsonPath('status', 'transporting');
        $this->assertAssignment($incident, $lead, 'transporting');
        $this->assertAssignment($incident, $backup, 'en_route');

        $this->move($admin, $incident, 'on_scene')->assertOk()->assertJsonPath('status', 'on_scene');
        $this->assertAssignment($incident, $lead, 'on_scene');
        $this->assertAssignment($incident, $backup, 'en_route');
    }

    public function test_someone_can_finish_their_part_while_others_continue(): void
    {
        [$incident, $lead, $backup] = $this->pair('transporting', 'on_scene');

        $this->finish($lead, $incident)->assertOk()->assertJsonPath('status', 'on_scene');

        $this->assertAssignment($incident, $lead, 'completed');
        $this->assertAssignment($incident, $backup, 'on_scene');
        $incident->refresh();
        $this->assertSame($backup->id, $incident->assigned_responder_id);
        $this->assertNull($incident->completed_at);
        // Their part is done, so nobody is sent in their place, and they are free again.
        $this->responder();
        $this->as($backup)->postJson('/api/presence/heartbeat');
        $this->assertSame(0, $incident->offers()->count());
        $this->as($lead)->postJson("/api/incidents/{$this->incident()->id}/assign")->assertOk();
        // They no longer have a say in it.
        $this->move($lead, $incident, 'cancelled')->assertForbidden();
    }

    public function test_the_last_one_has_to_close_the_incident_instead(): void
    {
        [$incident, $lead, $backup] = $this->pair('on_scene', 'on_scene');

        $this->finish($lead, $incident)->assertOk();
        $this->finish($backup, $incident)->assertConflict();

        $this->assertAssignment($incident, $backup, 'on_scene');
    }

    public function test_only_someone_on_an_open_incident_can_finish(): void
    {
        [$incident] = $this->pair('on_scene', 'on_scene');
        $this->finish($this->responder(), $incident)->assertForbidden();

        $done = $this->responder();
        $closed = $this->incident(['status' => 'resolved']);
        $this->assigned($closed, $done, 'completed');
        $this->finish($done, $closed)->assertConflict();
    }

    public function test_a_closed_incident_counts_everyone_who_took_part(): void
    {
        [$incident, $lead, $backup] = $this->pair('on_scene', 'on_scene');

        $this->finish($lead, $incident)->assertOk();
        $this->move($backup, $incident, 'resolved')->assertOk()
            ->assertJsonPath('responders_assigned', 2)
            ->assertJsonPath('responders_required', 2);
    }

    public function test_joining_brings_nobody_forward(): void
    {
        $first = $this->responder();
        $incident = $this->incident(['status' => 'on_scene', 'responders_required' => 2]);
        $this->assigned($incident, $first, 'on_scene');
        $second = $this->responder();

        $this->as($second)->postJson("/api/incidents/{$incident->id}/assign")->assertOk()
            ->assertJsonPath('data.status', 'on_scene');

        $this->assertAssignment($incident, $second, 'assigned');
    }

    public function test_the_patient_follows_the_responder_who_is_furthest(): void
    {
        $patient = $this->user('patient');
        [$incident, $lead, $backup] = $this->pair('en_route', 'en_route');
        $incident->update(['user_id' => $patient->id]);
        foreach ([[$lead, 14.60], [$backup, 14.70]] as [$responder, $latitude]) {
            $this->as($responder)->postJson("/api/incidents/{$incident->id}/responder-location", [
                'latitude' => $latitude,
                'longitude' => 121,
            ])->assertOk();
        }

        // Both are on the way: they see the one who was sent first, at that person's own position.
        $this->as($patient)->getJson('/api/rescue/active')
            ->assertJsonPath('data.responder.id', $lead->id)
            ->assertJsonPath('data.responder_location.latitude', 14.60)
            ->assertJsonPath('data.others', 1);

        $this->move($backup, $incident, 'on_scene')->assertOk();

        $this->as($patient)->getJson('/api/rescue/active')
            ->assertJsonPath('data.responder.id', $backup->id)
            ->assertJsonPath('data.responder_location.latitude', 14.70);
        $this->getJson("/api/incidents/{$incident->id}/responder-location")
            ->assertJsonPath('data.responder.id', $backup->id)
            ->assertJsonPath('data.location.latitude', 14.70);
    }

    public function test_the_timeline_shows_each_person_at_their_own_stage(): void
    {
        [$first, $second] = [$this->responder(), $this->responder()];
        $incident = $this->incident(['status' => 'on_scene', 'responders_required' => 2]);
        $this->assigned($incident, $first, 'on_scene');

        $this->as($second)->postJson("/api/incidents/{$incident->id}/assign")->assertSuccessful();
        $this->as($first)->postJson("/api/incidents/{$incident->id}/finish")->assertOk();

        $this->assertDatabaseHas('incident_status_updates', ['user_id' => $second->id, 'status' => 'acknowledged']);
        $this->assertDatabaseHas('incident_status_updates', [
            'user_id' => $first->id,
            'status' => 'on_scene',
            'notes' => 'Finished their part.',
        ]);
    }
}
