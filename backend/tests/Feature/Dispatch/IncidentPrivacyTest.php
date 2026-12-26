<?php

namespace Tests\Feature\Dispatch;

use App\Models\Incident;
use Illuminate\Support\Facades\Broadcast;
use PHPUnit\Framework\Attributes\DataProvider;

/** Patients see only the incidents they reported. Staff see all of them. */
class IncidentPrivacyTest extends DispatchTestCase
{
    public function test_a_patient_lists_only_their_own_incidents(): void
    {
        $patient = $this->user('patient');
        $own = $this->incident(['user_id' => $patient->id]);
        $this->incident(['user_id' => $this->user('patient')->id]);
        $this->incident(['user_id' => null]);
        $this->as($patient);

        $this->assertSame([$own->id], $this->getJson('/api/incidents')->assertOk()->json('data.*.id'));

        $this->getJson('/api/incidents?per_page=10')->assertOk()
            ->assertJsonPath('meta.pagination.total', 1);
    }

    public function test_a_patient_can_open_their_own_incident(): void
    {
        $patient = $this->user('patient');
        $own = $this->incident(['user_id' => $patient->id]);
        $this->as($patient);

        $this->getJson("/api/incidents/{$own->id}")->assertOk()->assertJsonPath('id', $own->id);
        $this->getJson("/api/incidents/{$own->id}/history")->assertOk();
    }

    public function test_a_patient_cannot_open_someone_elses_incident(): void
    {
        $other = $this->incident(['user_id' => $this->user('patient')->id]);
        $unowned = $this->incident(['user_id' => null]);
        $this->as($this->user('patient'));

        foreach ([$other, $unowned] as $incident) {
            $this->getJson("/api/incidents/{$incident->id}")->assertForbidden();
            $this->getJson("/api/incidents/{$incident->id}/history")->assertForbidden();
        }
    }

    public function test_a_patient_cannot_analyse_messages_against_someone_elses_incident(): void
    {
        $patient = $this->user('patient');
        $own = $this->incident(['user_id' => $patient->id]);
        $other = $this->incident(['user_id' => $this->user('patient')->id]);
        $this->as($patient);

        $this->postJson('/api/nlp/analyze-message', ['message' => 'Help', 'incident_id' => $other->id])
            ->assertForbidden();
        $this->postJson('/api/nlp/analyze-conversation', [
            'messages' => ['Help'],
            'incident_id' => $other->id,
        ])->assertForbidden();
        $this->postJson('/api/nlp/analyze-message', ['message' => 'Help', 'incident_id' => $own->id])
            ->assertOk();
    }

    public function test_a_patient_cannot_read_or_join_someone_elses_incident_chat(): void
    {
        $victim = $this->user('patient');
        $responder = $this->responder();
        $this->as($victim)->postJson('/api/chat/messages', [
            'receiver_id' => $responder->id,
            'message' => 'private words',
            'emergency_payload' => ['type' => 'sos'],
        ])->assertCreated();
        $incident = Incident::sole();
        $conversation = $incident->conversation_id;

        $this->getJson("/api/chat/messages/{$responder->id}?incident_id={$incident->id}")
            ->assertOk()->assertSee('private words');

        $this->as($this->user('patient'));
        $this->getJson("/api/chat/messages/{$responder->id}?incident_id={$incident->id}")->assertForbidden();
        $this->getJson("/api/chat/messages/{$responder->id}?conversation_id={$conversation}")->assertForbidden();
        $this->postJson('/api/chat/messages', [
            'receiver_id' => $responder->id,
            'message' => 'hello',
            'incident_id' => $this->incident(['user_id' => $victim->id])->id,
        ])->assertForbidden();

        $this->as($this->responder())
            ->getJson("/api/chat/messages/{$victim->id}?incident_id={$incident->id}")
            ->assertOk()->assertSee('private words');
    }

    public function test_patients_cannot_join_the_live_incident_channel(): void
    {
        $join = Broadcast::getChannels()->get('incidents');

        $this->assertFalse($join($this->user('patient')));
    }

    #[DataProvider('staff')]
    public function test_staff_see_every_incident(string $role): void
    {
        $incident = $this->incident(['user_id' => $this->user('patient')->id]);
        $this->incident(['user_id' => null]);
        $user = $this->user($role);
        $this->as($user);

        $this->getJson('/api/incidents')->assertOk()->assertJsonCount(2, 'data');
        $this->getJson("/api/incidents/{$incident->id}")->assertOk();
        $this->getJson("/api/incidents/{$incident->id}/history")->assertOk();
        $this->assertIsArray(Broadcast::getChannels()->get('incidents')($user));
    }

    public static function staff(): array
    {
        return ['admin' => ['admin'], 'responder' => ['responder'], 'logistics' => ['logistics']];
    }
}
