<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Models\Incident;
use App\Models\User;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;

/** POST and DELETE /api/incidents/{incident}/safe-report */
class SafeReportTest extends DispatchTestCase
{
    private User $patient;

    protected function setUp(): void
    {
        parent::setUp();
        $this->patient = $this->user('patient', ['phone' => '09171234567']);
    }

    private function report(Incident $incident, string $kind = 'safe', ?string $note = null, ?User $by = null)
    {
        return $this->as($by ?? $this->patient)
            ->postJson("/api/incidents/{$incident->id}/safe-report", ['kind' => $kind, 'note' => $note]);
    }

    private function own(array $attributes = []): Incident
    {
        return $this->incident(['user_id' => $this->patient->id, ...$attributes]);
    }

    #[DataProvider('kinds')]
    public function test_it_informs_responders_without_cancelling_anything(string $kind, string $timeline): void
    {
        $responder = $this->responder();
        $incident = $this->own(['status' => 'en_route']);
        $this->assigned($incident, $responder, 'en_route');

        $this->report($incident, $kind, 'My son pressed it')->assertOk()
            ->assertJsonPath('data.kind', $kind)
            ->assertJsonPath('data.note', 'My son pressed it');

        $this->assertSame('en_route', $incident->fresh()->status);
        $this->assertAssignment($incident, $responder, 'en_route');
        $this->assertDatabaseHas('incident_status_updates', [
            'incident_id' => $incident->id,
            'user_id' => $this->patient->id,
            'status' => 'en_route',
            'notes' => "{$timeline}: My son pressed it",
        ]);
        $this->as($responder)->getJson("/api/incidents/{$incident->id}")
            ->assertJsonPath('safe_report.kind', $kind)
            ->assertJsonPath('safe_report.note', 'My son pressed it');
        Event::assertDispatched(IncidentUpdated::class, fn ($event) => $event->broadcastWith()['incident']['safe_report']['kind'] === $kind);
    }

    public static function kinds(): array
    {
        return [
            'safe' => ['safe', 'Patient says they are safe'],
            'false alarm' => ['false_alarm', 'Patient says it was a false alarm'],
        ];
    }

    public function test_the_search_for_a_responder_goes_on_and_they_are_told(): void
    {
        $incident = $this->own();
        $this->report($incident, 'false_alarm')->assertOk();

        $this->as($this->responder())->postJson('/api/presence/heartbeat')
            ->assertJsonPath('offer.incident.id', $incident->id)
            ->assertJsonPath('offer.incident.safe_report.kind', 'false_alarm');
    }

    public function test_the_patient_sees_their_own_report_while_waiting_and_during_a_rescue(): void
    {
        $incident = $this->own();
        $this->report($incident)->assertOk();
        $this->getJson('/api/rescue/active')->assertJsonPath('waiting_sos.safe_report.kind', 'safe');

        $this->assigned($incident, $this->responder());
        $incident->update(['status' => 'acknowledged']);
        $this->getJson('/api/rescue/active')->assertJsonPath('data.incident.safe_report.kind', 'safe');
    }

    public function test_the_patient_can_take_it_back(): void
    {
        $incident = $this->own();
        $this->report($incident)->assertOk();

        $this->deleteJson("/api/incidents/{$incident->id}/safe-report")->assertOk()->assertJsonPath('data', null);
        $this->deleteJson("/api/incidents/{$incident->id}/safe-report")->assertOk();

        $this->getJson("/api/incidents/{$incident->id}")->assertJsonPath('safe_report', null);
        $this->assertSame(1, $incident->statusUpdates()->where('notes', 'Patient still needs help.')->count());
    }

    public function test_sending_the_sos_again_takes_it_back(): void
    {
        $this->as($this->patient)->postJson('/api/sos', ['triggered_at' => 'first'])->assertCreated();
        $incident = Incident::sole();
        $this->report($incident)->assertOk();

        // The location of the first press can still arrive after the report.
        $this->postJson('/api/sos', ['triggered_at' => 'first', 'latitude' => 14.6, 'longitude' => 121])->assertCreated();
        $this->assertSame('safe', $incident->fresh()->safe_report);

        $this->postJson('/api/sos', ['triggered_at' => 'second'])->assertCreated();
        $this->assertNull($incident->fresh()->safe_report);
    }

    public function test_the_same_report_twice_is_written_down_once(): void
    {
        $incident = $this->own();
        $this->report($incident)->assertOk();
        $this->report($incident)->assertOk();
        $this->assertSame(1, $incident->statusUpdates()->where('notes', 'Patient says they are safe.')->count());

        $this->report($incident, 'false_alarm')->assertOk()->assertJsonPath('data.kind', 'false_alarm');
    }

    public function test_only_the_patient_who_sent_the_sos_can_report(): void
    {
        $responder = $this->responder();
        $incident = $this->own(['status' => 'en_route']);
        $this->assigned($incident, $responder, 'en_route');

        foreach ([$this->user('patient'), $responder, $this->user('admin')] as $other) {
            $this->report($incident, by: $other)->assertForbidden();
            $this->deleteJson("/api/incidents/{$incident->id}/safe-report")->assertForbidden();
        }
        $this->assertNull($incident->fresh()->safe_report);
    }

    public function test_a_closed_incident_refuses_it(): void
    {
        $incident = $this->own(['status' => 'resolved']);

        $this->report($incident)->assertStatus(409);
        $this->deleteJson("/api/incidents/{$incident->id}/safe-report")->assertStatus(409);
    }

    public function test_an_unknown_kind_is_refused(): void
    {
        $this->report($this->own(), 'maybe')->assertUnprocessable();
    }

    public function test_reopening_an_incident_forgets_the_report(): void
    {
        $incident = $this->own();
        $this->report($incident, 'false_alarm')->assertOk();
        $this->as($this->user('admin'));

        $this->postJson("/api/incidents/{$incident->id}/status", ['status' => 'cancelled'])->assertOk()
            ->assertJsonPath('safe_report.kind', 'false_alarm');
        $this->postJson("/api/incidents/{$incident->id}/status", ['status' => 'reported', 'notes' => 'It was real'])->assertOk()
            ->assertJsonPath('safe_report', null);
    }

    public function test_nobody_closes_it_on_a_report_the_patient_has_taken_back(): void
    {
        $responder = $this->responder();
        $incident = $this->own(['status' => 'en_route']);
        $this->assigned($incident, $responder, 'en_route');
        $this->report($incident)->assertOk();
        $this->deleteJson("/api/incidents/{$incident->id}/safe-report")->assertOk();
        $close = ['status' => 'resolved', 'relies_on_safe_report' => true];

        foreach ([$responder, $this->user('admin')] as $staff) {
            $this->as($staff)->postJson("/api/incidents/{$incident->id}/status", $close)->assertStatus(409)
                ->assertJsonPath('message', 'The patient has just said that they still need help.');
        }
        $this->assertSame('en_route', $incident->fresh()->status);

        $this->report($incident)->assertOk();
        $this->as($responder)->postJson("/api/incidents/{$incident->id}/status", $close)->assertOk()
            ->assertJsonPath('status', 'resolved');
    }

    public function test_only_admins_are_given_the_patients_phone_number_in_the_list(): void
    {
        $this->own();

        $this->as($this->user('admin'))->getJson('/api/incidents')
            ->assertJsonPath('data.0.patient', ['name' => $this->patient->name, 'phone' => '09171234567']);
        foreach (['responder', 'logistics'] as $role) {
            $this->as($this->user($role))->getJson('/api/incidents')->assertOk()->assertDontSee('09171234567');
        }
    }

    public function test_the_phone_number_is_never_sent_to_everyone_live(): void
    {
        $incident = $this->own()->load('user');
        $request = request();
        $request->setUserResolver(fn () => $this->user('admin'));

        $this->assertArrayNotHasKey('patient', (new IncidentUpdated($incident))->broadcastWith()['incident']);
    }
}
