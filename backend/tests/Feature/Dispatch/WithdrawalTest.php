<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Facades\Event;

/** POST /api/incidents/{incident}/withdraw */
class WithdrawalTest extends DispatchTestCase
{
    private function withdraw(User $user, Incident $incident, ?string $reason = 'Vehicle broke down')
    {
        return $this->as($user)->postJson("/api/incidents/{$incident->id}/withdraw", ['reason' => $reason]);
    }

    public function test_the_incident_goes_back_in_the_queue_when_its_only_responder_leaves(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();
        $incident = $this->incident([
            'user_id' => $patient->id,
            'status' => 'on_scene',
            'assigned_responder_id' => $responder->id,
        ]);
        $this->assigned($incident, $responder, 'on_scene');

        $this->withdraw($responder, $incident)->assertOk()->assertJsonPath('status', 'reported');

        $this->assertAssignment($incident, $responder, 'cancelled');
        $this->assertNull($incident->refresh()->assigned_responder_id);
        $entry = $incident->statusUpdates()->whereNotNull('user_id')->sole();
        $this->assertSame('reported', $entry->status);
        $this->assertSame('Withdrew: Vehicle broke down', $entry->notes);
        Event::assertDispatched(IncidentUpdated::class);

        // The patient is told the truth: they are waiting again.
        $this->as($patient)->getJson('/api/rescue/active')
            ->assertJsonPath('has_active_rescue', false)
            ->assertJsonPath('waiting_sos.incident_id', $incident->id);
    }

    public function test_the_stage_stays_while_someone_else_is_still_on_it(): void
    {
        $leaving = $this->responder();
        $staying = $this->responder();
        $incident = $this->incident([
            'status' => 'on_scene',
            'responders_required' => 2,
            'assigned_responder_id' => $leaving->id,
        ]);
        $this->assigned($incident, $leaving, 'on_scene');
        $this->assigned($incident, $staying, 'on_scene');

        $this->withdraw($leaving, $incident)->assertOk();

        $this->assertAssignment($incident, $staying, 'on_scene');
        $incident->refresh();
        $this->assertSame('on_scene', $incident->status);
        $this->assertSame($staying->id, $incident->assigned_responder_id);
    }

    public function test_the_stage_follows_whoever_is_left(): void
    {
        $leaving = $this->responder();
        $staying = $this->responder();
        $incident = $this->incident(['status' => 'on_scene', 'responders_required' => 2]);
        $this->assigned($incident, $leaving, 'on_scene');
        $this->assigned($incident, $staying, 'en_route');

        $this->withdraw($leaving, $incident)->assertOk()->assertJsonPath('status', 'en_route');
    }

    public function test_a_replacement_is_sought_and_told_why_even_during_transport(): void
    {
        $leaving = $this->responder(['name' => 'Ben Santos']);
        $staying = $this->responder();
        $next = $this->responder();
        $incident = $this->incident(['status' => 'transporting', 'responders_required' => 2]);
        $this->assigned($incident, $leaving, 'on_scene');
        $this->assigned($incident, $staying, 'transporting');

        $this->withdraw($leaving, $incident)->assertOk()
            ->assertJsonPath('status', 'transporting')
            ->assertJsonPath('support.needed', 1)
            ->assertJsonPath('support.note', 'Replaces Ben Santos, who left: Vehicle broke down');

        $this->assertSame($next->id, $incident->offers()->sole()->responder_id);
    }

    /** Closing by mistake is not leaving: they can be asked again when it is reopened. */
    public function test_someone_on_a_cancelled_incident_is_asked_again_when_it_is_reopened(): void
    {
        $responder = $this->responder();
        $admin = $this->user('admin');
        $incident = $this->incident(['status' => 'on_scene']);
        $this->assigned($incident, $responder, 'on_scene');

        $this->as($admin)->postJson("/api/incidents/{$incident->id}/status", ['status' => 'cancelled'])->assertOk();
        $this->postJson("/api/incidents/{$incident->id}/status", ['status' => 'reported', 'notes' => 'Mistake'])->assertOk();

        $this->assertSame($responder->id, $incident->offers()->sole()->responder_id);
    }

    public function test_the_responder_is_free_afterwards(): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => 'acknowledged']);
        $this->assigned($incident, $responder);
        $next = $this->incident();

        $this->withdraw($responder, $incident)->assertOk();

        $this->postJson("/api/incidents/{$next->id}/assign")->assertOk();
    }

    public function test_a_reason_is_needed(): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => 'acknowledged']);
        $this->assigned($incident, $responder);

        $this->withdraw($responder, $incident, '  ')->assertUnprocessable();

        $this->assertAssignment($incident, $responder, 'assigned');
    }

    public function test_only_someone_on_an_open_incident_can_withdraw(): void
    {
        $open = $this->incident(['status' => 'on_scene']);
        $this->assigned($open, $this->responder(), 'on_scene');
        $this->withdraw($this->responder(), $open)->assertForbidden();

        $finished = $this->responder();
        $closed = $this->incident(['status' => 'resolved']);
        $this->assigned($closed, $finished, 'completed');
        $this->withdraw($finished, $closed)->assertConflict();

        $this->assertSame('resolved', $closed->refresh()->status);
    }
}
