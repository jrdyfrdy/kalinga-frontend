<?php

namespace Tests\Feature\Dispatch;

use App\Models\Incident;
use App\Models\User;

/** POST /api/chat/messages with an emergency_payload: an SOS sent to someone the patient is messaging. */
class SosChatTest extends DispatchTestCase
{
    private function sos(User $sender, ?User $receiver)
    {
        return $this->as($sender)->postJson('/api/chat/messages', [
            'receiver_id' => $receiver?->id,
            'message' => 'Emergency SOS activated by patient.',
            'emergency_payload' => [
                'type' => 'sos',
                'latitude' => 14.5898,
                'longitude' => 120.9816,
                'location_label' => 'Manila City Hall',
            ],
        ]);
    }

    private function acceptOffer(User $responder): void
    {
        $offer = $responder->offers()->where('status', 'pending')->sole();
        $this->as($responder)->postJson("/api/offers/{$offer->id}/accept")->assertOk();
    }

    public function test_the_responder_is_asked_and_nothing_is_promised_yet(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();

        $this->sos($patient, $responder)->assertCreated()
            ->assertJsonMissingPath('data.autoReply')
            ->assertJsonPath('data.sos.status', 'reported');

        $incident = Incident::sole();
        $this->assertSame($patient->id, $incident->user_id);
        $this->assertSame(self::SCENE, $incident->latlng);
        $this->assertSame($responder->id, $incident->offers()->sole()->responder_id);
        $this->assertNotAssigned($incident, $responder);
    }

    public function test_an_offline_responder_is_not_assigned_and_nothing_is_promised(): void
    {
        $responder = $this->responder();
        $this->takeOffline($responder);

        $this->sos($this->user('patient'), $responder)->assertCreated()->assertJsonMissingPath('data.autoReply');

        $incident = Incident::sole();
        $this->assertSame('reported', $incident->status);
        $this->assertNotAssigned($incident, $responder);
    }

    public function test_a_second_sos_does_not_create_a_second_incident(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();

        $this->sos($patient, $responder)->assertCreated();
        $this->sos($patient, $responder)->assertCreated();

        $this->assertSame(1, Incident::count());
    }

    public function test_only_patients_create_incidents_this_way(): void
    {
        $this->sos($this->responder(), $this->responder())->assertCreated();

        $this->assertSame(0, Incident::count());
    }

    public function test_the_reply_says_who_is_assigned(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder(['name' => 'Ana Cruz']);
        $this->sos($patient, $responder)->assertCreated();
        $this->acceptOffer($responder);

        $this->sos($patient, $responder)->assertCreated()
            ->assertJsonPath('data.sos.incident_id', Incident::sole()->id)
            ->assertJsonPath('data.sos.status', 'acknowledged')
            ->assertJsonPath('data.sos.responder.name', 'Ana Cruz');
    }

    public function test_the_reply_says_when_nobody_is_assigned(): void
    {
        $responder = $this->responder();
        $this->takeOffline($responder);

        $this->sos($this->user('patient'), $responder)->assertCreated()
            ->assertJsonPath('data.sos.status', 'reported')
            ->assertJsonPath('data.sos.responder', null);
    }

    public function test_a_repeat_sos_asks_the_responder_once_they_are_available(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();
        $this->takeOffline($responder);
        $this->sos($patient, $responder)->assertCreated();

        $this->bringOnline($responder);
        $this->sos($patient, $responder)->assertCreated();

        $this->assertSame($responder->id, Incident::sole()->offers()->sole()->responder_id);
    }

    public function test_a_repeat_sos_to_another_responder_stays_with_the_first(): void
    {
        $patient = $this->user('patient');
        $first = $this->responder();
        $second = $this->responder();
        $this->sos($patient, $first)->assertCreated();
        $this->acceptOffer($first);

        $this->sos($patient, $second)->assertCreated()
            ->assertJsonMissingPath('data.autoReply')
            ->assertJsonPath('data.sos.responder.id', $first->id);

        $this->assertNotAssigned(Incident::sole(), $second);
    }

    public function test_a_repeat_sos_keeps_the_responders_progress(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();
        $this->sos($patient, $responder)->assertCreated();
        $this->acceptOffer($responder);
        $incident = Incident::sole();
        $incident->assignments()->update(['status' => 'on_scene']);

        $this->sos($patient, $responder)->assertCreated();

        $this->assertAssignment($incident, $responder, 'on_scene');
    }

    public function test_an_sos_from_the_button_continues_in_the_chat(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();
        $this->as($patient)->postJson('/api/sos')->assertCreated();

        $this->sos($patient, $responder)->assertCreated();
        $this->acceptOffer($responder);

        $incident = Incident::sole();
        $this->assertAssignment($incident, $responder, 'assigned');
        $this->assertNotNull($incident->conversation_id);
    }

    public function test_a_busy_responder_is_not_assigned_and_the_sos_still_waits(): void
    {
        $responder = $this->responder();
        $current = $this->incident(['status' => 'transporting']);
        $this->assigned($current, $responder, 'en_route');

        $this->sos($patient = $this->user('patient'), $responder)->assertCreated()
            ->assertJsonMissingPath('data.autoReply')
            ->assertJsonPath('data.sos.status', 'reported');

        $this->assertAssignment($current, $responder, 'en_route');
        $this->assertNotAssigned(Incident::where('user_id', $patient->id)->sole(), $responder);
    }
}
