<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Models\Conversation;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/** POST /api/incidents/{incident}/status */
class IncidentStatusTest extends DispatchTestCase
{
    private function changeStatus(User $user, Incident $incident, string $status, array $extra = [])
    {
        return $this->as($user)->postJson("/api/incidents/{$incident->id}/status", ['status' => $status, ...$extra]);
    }

    #[DataProvider('progress')]
    public function test_the_responders_progress_follows_the_incident(string $status, string $assignment): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => 'acknowledged']);
        $this->assigned($incident, $responder);

        $this->changeStatus($responder, $incident, $status, ['notes' => 'Update'])->assertOk();

        $this->assertSame($status, $incident->refresh()->status);
        $this->assertAssignment($incident, $responder, $assignment);
        $this->assertDatabaseHas('incident_status_updates', [
            'incident_id' => $incident->id,
            'user_id' => $responder->id,
            'status' => $status,
            'notes' => 'Update',
        ]);
        Event::assertDispatched(IncidentUpdated::class);
    }

    public static function progress(): array
    {
        return [
            'en route' => ['en_route', 'en_route'],
            'on scene' => ['on_scene', 'on_scene'],
            'transporting' => ['transporting', 'transporting'],
            'resolved' => ['resolved', 'completed'],
            'cancelled' => ['cancelled', 'cancelled'],
        ];
    }

    public function test_closing_an_incident_records_when(): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => 'on_scene']);
        $this->assigned($incident, $responder, 'on_scene');

        $this->changeStatus($responder, $incident, 'resolved')->assertOk();

        $this->assertNotNull($incident->refresh()->completed_at);
    }

    public function test_unknown_statuses_and_patients_are_refused(): void
    {
        $incident = $this->incident();

        $this->changeStatus($this->responder(), $incident, 'teleported')->assertUnprocessable();
        $this->changeStatus($this->user('patient'), $incident, 'cancelled')->assertForbidden();

        $this->assertSame('reported', $incident->refresh()->status);
    }

    #[DataProvider('closings')]
    public function test_closing_an_incident_frees_everyone(string $status, string $assignment): void
    {
        $lead = $this->responder();
        $backup = $this->responder();
        $incident = $this->incident(['status' => 'on_scene', 'responders_required' => 2]);
        $this->assigned($incident, $lead, 'on_scene');
        $this->assigned($incident, $backup, 'on_scene');

        $this->changeStatus($lead, $incident, $status)->assertOk();

        $this->assertAssignment($incident, $lead, $assignment);
        $this->assertAssignment($incident, $backup, $assignment);

        $next = $this->incident();
        $this->as($backup)->postJson("/api/incidents/{$next->id}/assign")->assertOk();
    }

    public static function closings(): array
    {
        return ['resolved' => ['resolved', 'completed'], 'cancelled' => ['cancelled', 'cancelled']];
    }

    public function test_closing_keeps_the_record_of_someone_who_left_earlier(): void
    {
        $lead = $this->responder();
        $left = $this->responder();
        $incident = $this->incident(['status' => 'on_scene']);
        $this->assigned($incident, $lead, 'on_scene');
        $this->assigned($incident, $left, 'cancelled');

        $this->changeStatus($lead, $incident, 'resolved')->assertOk();

        $this->assertAssignment($incident, $left, 'cancelled');
    }

    #[DataProvider('outsiders')]
    public function test_people_who_are_not_assigned_cannot_change_an_incident(string $role): void
    {
        $incident = $this->incident(['status' => 'on_scene']);
        $this->assigned($incident, $this->responder(), 'on_scene');

        $this->changeStatus($this->user($role), $incident, 'cancelled')->assertForbidden();

        $this->assertSame('on_scene', $incident->refresh()->status);
    }

    public static function outsiders(): array
    {
        return ['another responder' => ['responder'], 'logistics' => ['logistics']];
    }

    public function test_someone_who_left_can_no_longer_change_it(): void
    {
        $left = $this->responder();
        $incident = $this->incident(['status' => 'on_scene']);
        $this->assigned($incident, $this->responder(), 'on_scene');
        $this->assigned($incident, $left, 'cancelled');

        $this->changeStatus($left, $incident, 'resolved')->assertForbidden();
    }

    public function test_an_admin_can_change_an_incident(): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => 'acknowledged']);
        $this->assigned($incident, $responder);

        $this->changeStatus($this->user('admin'), $incident, 'en_route')->assertOk();

        $this->assertSame('en_route', $incident->refresh()->status);
    }

    #[DataProvider('moves')]
    public function test_stages_can_skip_forward_or_go_back_one(string $from, string $to, bool $allowed): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => $from]);
        $this->assigned($incident, $responder, $from === 'acknowledged' ? 'assigned' : $from);

        $this->changeStatus($responder, $incident, $to)->assertStatus($allowed ? 200 : 409);

        $this->assertSame($allowed ? $to : $from, $incident->refresh()->status);
    }

    public static function moves(): array
    {
        return [
            'skip forward' => ['acknowledged', 'transporting', true],
            'skip to the end' => ['acknowledged', 'resolved', true],
            'back one' => ['on_scene', 'en_route', true],
            'back two' => ['transporting', 'en_route', false],
            'same stage, to add a note' => ['on_scene', 'on_scene', true],
            'back to reported while someone is on it' => ['acknowledged', 'reported', false],
        ];
    }

    public function test_statuses_dropped_from_the_design_are_refused(): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => 'on_scene']);
        $this->assigned($incident, $responder, 'on_scene');

        foreach (['hospital_transfer', 'needs_support'] as $status) {
            $this->changeStatus($responder, $incident, $status)->assertUnprocessable();
        }
        $this->assertSame('on_scene', $incident->refresh()->status);
    }

    /** The patient is told help is on the way from "acknowledged" on, so somebody must be. */
    public function test_an_incident_with_nobody_on_it_cannot_move_forward(): void
    {
        $incident = $this->incident();
        $admin = $this->user('admin');

        $this->changeStatus($admin, $incident, 'en_route')->assertConflict();
        $this->changeStatus($admin, $incident, 'cancelled')->assertOk();
    }

    public function test_an_admin_can_put_an_abandoned_incident_back_in_the_queue(): void
    {
        $incident = $this->incident(['status' => 'on_scene']);

        $this->changeStatus($this->user('admin'), $incident, 'reported')->assertOk();

        $this->assertSame('reported', $incident->refresh()->status);
    }

    #[DataProvider('closings')]
    public function test_a_closed_incident_stays_closed(string $status): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => $status, 'completed_at' => now()]);
        $this->assigned($incident, $responder, 'completed');

        $this->changeStatus($responder, $incident, 'reported', ['notes' => 'Again'])->assertConflict();
        $this->changeStatus($this->user('admin'), $incident, 'on_scene', ['notes' => 'Again'])->assertConflict();

        $this->assertSame($status, $incident->refresh()->status);
    }

    public function test_an_admin_can_reopen_an_incident_with_a_reason(): void
    {
        $admin = $this->user('admin');
        $incident = $this->incident([
            'status' => 'resolved',
            'completed_at' => now(),
            'assigned_responder_id' => $this->responder()->id,
        ]);

        $this->changeStatus($admin, $incident, 'reported')->assertConflict();
        $this->changeStatus($admin, $incident, 'reported', ['notes' => 'Patient called again'])->assertOk();

        $incident->refresh();
        $this->assertSame('reported', $incident->status);
        $this->assertNull($incident->completed_at);
        $this->assertNull($incident->assigned_responder_id);
    }

    public function test_closing_archives_the_conversation_and_reopening_brings_it_back(): void
    {
        $responder = $this->responder();
        $patient = $this->user('patient');
        $conversation = Conversation::create(['user_id1' => $patient->id, 'user_id2' => $responder->id]);
        $incident = $this->incident(['status' => 'on_scene', 'conversation_id' => $conversation->id]);
        $this->assigned($incident, $responder, 'on_scene');

        $this->changeStatus($responder, $incident, 'resolved')->assertOk();

        $this->assertTrue($conversation->refresh()->is_archived);

        $this->changeStatus($this->user('admin'), $incident, 'reported', ['notes' => 'Closed by mistake'])->assertOk();

        $this->assertFalse($conversation->refresh()->is_archived);
    }

    public function test_the_conversation_stays_open_while_another_incident_uses_it(): void
    {
        $responder = $this->responder();
        $patient = $this->user('patient');
        $conversation = Conversation::create(['user_id1' => $patient->id, 'user_id2' => $responder->id]);
        $incident = $this->incident(['status' => 'on_scene', 'conversation_id' => $conversation->id]);
        $this->assigned($incident, $responder, 'on_scene');
        $this->incident(['conversation_id' => $conversation->id]);

        $this->changeStatus($responder, $incident, 'resolved')->assertOk();

        $this->assertFalse((bool) $conversation->refresh()->is_archived);
    }
}
