<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Models\Conversation;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/** POST /api/incidents/{incident}/assign */
class ManualAssignmentTest extends DispatchTestCase
{
    public function test_a_responder_can_join_an_incident(): void
    {
        $responder = $this->responder();
        $incident = $this->incident();

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")->assertOk();

        $this->assertAssignment($incident, $responder, 'assigned');
        $incident->refresh();
        $this->assertSame('acknowledged', $incident->status);
        $this->assertSame($responder->id, $incident->assigned_responder_id);
        Event::assertDispatched(IncidentUpdated::class);
    }

    #[DataProvider('unavailableResponders')]
    public function test_an_unavailable_responder_is_refused(array $user, string $duty, bool $online): void
    {
        $responder = $this->responder($user, $duty);
        $online ?: $this->takeOffline($responder);
        $incident = $this->incident();

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")->assertConflict();

        $this->assertNotAssigned($incident, $responder);
        $this->assertSame('reported', $incident->refresh()->status);
    }

    public static function unavailableResponders(): array
    {
        return [
            'offline' => [[], 'On Duty', false],
            'off duty' => [[], 'Off Duty', true],
            'on leave' => [[], 'On Leave', true],
            'account disabled' => [['is_active' => false], 'On Duty', true],
            'marked unavailable' => [['availability' => 'busy'], 'On Duty', true],
        ];
    }

    public function test_a_full_incident_refuses_another_responder(): void
    {
        $incident = $this->incident(['status' => 'acknowledged']);
        $this->assigned($incident, $this->responder());
        $late = $this->responder();

        $this->as($late)->postJson("/api/incidents/{$incident->id}/assign")->assertConflict();

        $this->assertNotAssigned($incident, $late);
    }

    public function test_patients_cannot_assign(): void
    {
        $incident = $this->incident();

        $this->as($this->user('patient'))->postJson("/api/incidents/{$incident->id}/assign")->assertForbidden();
    }

    public function test_joining_is_written_in_the_timeline(): void
    {
        $responder = $this->responder();
        $incident = $this->incident();

        $this->as($responder)
            ->postJson("/api/incidents/{$incident->id}/assign", ['notes' => 'Two minutes away'])
            ->assertOk();

        $entry = $incident->statusUpdates()->sole();
        $this->assertSame('acknowledged', $entry->status);
        $this->assertSame($responder->id, $entry->user_id);
        $this->assertSame('Two minutes away', $entry->notes);
    }

    public function test_a_responder_cannot_be_on_two_incidents(): void
    {
        $responder = $this->responder();
        $first = $this->incident(['status' => 'transporting']);
        $this->assigned($first, $responder, 'en_route');
        $second = $this->incident();

        $this->as($responder)->postJson("/api/incidents/{$second->id}/assign")
            ->assertConflict()
            ->assertJsonPath('message', "This responder is already on incident #{$first->id}.");

        $this->assertNotAssigned($second, $responder);
        $this->assertSame('reported', $second->refresh()->status);
    }

    /** The patient wrote to someone who was busy, and somebody else took the incident. */
    public function test_the_responder_who_joins_can_message_the_patient(): void
    {
        $patient = $this->user('patient');
        $chat = Conversation::create(['user_id1' => $patient->id, 'user_id2' => $this->responder()->id]);
        $incident = $this->incident(['user_id' => $patient->id, 'conversation_id' => $chat->id]);
        $responder = $this->responder();

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")->assertOk();

        $this->postJson('/api/chat/messages', [
            'receiver_id' => $patient->id,
            'message' => 'On my way',
            'incident_id' => $incident->id,
        ])->assertCreated();
    }

    /** Older versions closed incidents without ending everyone's assignment. */
    public function test_an_assignment_left_over_on_a_closed_incident_does_not_count(): void
    {
        $responder = $this->responder();
        $this->assigned($this->incident(['status' => 'resolved']), $responder, 'on_scene');
        $incident = $this->incident();

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")->assertOk();
    }

    public function test_a_responder_on_a_delivery_is_busy_until_it_ends(): void
    {
        $responder = $this->responder();
        $delivery = $this->delivery($responder);
        $incident = $this->incident();

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")
            ->assertConflict()
            ->assertJsonPath('message', 'This responder is on a supply delivery.');

        $delivery->update(['status' => 'delivered']);

        $this->postJson("/api/incidents/{$incident->id}/assign")->assertOk();
    }

    /** One of the two routes that finish a delivery updates only the supply request. */
    #[DataProvider('finishedDeliveries')]
    public function test_a_finished_supply_request_also_ends_the_delivery(string $status): void
    {
        $responder = $this->responder();
        $this->delivery($responder)->request->update(['status' => $status]);

        $this->as($responder)->postJson("/api/incidents/{$this->incident()->id}/assign")->assertOk();
    }

    public static function finishedDeliveries(): array
    {
        return ['delivered' => ['delivered'], 'verified' => ['verified'], 'failed' => ['failed'], 'rejected' => ['rejected']];
    }

    public function test_joining_again_keeps_the_responders_progress(): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => 'on_scene']);
        $this->assigned($incident, $responder, 'on_scene');

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")->assertOk();

        $this->assertAssignment($incident, $responder, 'on_scene');
        $this->assertSame(0, $incident->statusUpdates()->count());
    }

    #[DataProvider('finalStatuses')]
    public function test_a_closed_incident_cannot_be_joined(string $status): void
    {
        $responder = $this->responder();
        $incident = $this->incident(['status' => $status]);

        $this->as($responder)->postJson("/api/incidents/{$incident->id}/assign")->assertConflict();

        $this->assertNotAssigned($incident, $responder);
    }

    public static function finalStatuses(): array
    {
        return ['resolved' => ['resolved'], 'cancelled' => ['cancelled']];
    }

    #[DataProvider('whoMayAssign')]
    public function test_only_admins_choose_somebody_else(string $role, int $expected): void
    {
        $chosen = $this->responder();
        $incident = $this->incident();
        $actor = $role === 'responder' ? $this->responder() : $this->user($role);

        $this->as($actor)
            ->postJson("/api/incidents/{$incident->id}/assign", ['responder_id' => $chosen->id])
            ->assertStatus($expected);

        $this->assertNotAssigned($incident, $chosen);
        $this->assertSame($expected === 200, $chosen->offers()->where('incident_id', $incident->id)->exists());
    }

    public static function whoMayAssign(): array
    {
        return ['admin' => ['admin', 200], 'responder' => ['responder', 403], 'logistics' => ['logistics', 403]];
    }
}
