<?php

namespace Tests\Feature\Dispatch;

use App\Events\IncidentUpdated;
use App\Events\OfferChanged;
use App\Models\Incident;
use App\Models\IncidentOffer;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Event;

/** The server offers an incident to the nearest free responder, who has 60 seconds to accept. */
class OfferTest extends DispatchTestCase
{
    private const NEAR = [14.5900, 120.9820];
    private const FAR = [14.6760, 121.0437]; // Quezon City

    private function checkIn(User $user, ?array $at = null)
    {
        return $this->as($user)->postJson('/api/presence/heartbeat', $at
            ? ['latitude' => $at[0], 'longitude' => $at[1]]
            : []);
    }

    private function sos(?User $patient = null): Incident
    {
        $id = $this->as($patient ?? $this->user('patient'))
            ->postJson('/api/sos', ['latitude' => 14.5898, 'longitude' => 120.9816])
            ->assertCreated()->json('data.incident_id');

        return Incident::findOrFail($id);
    }

    private function accept(User $user, IncidentOffer $offer)
    {
        return $this->as($user)->postJson("/api/offers/{$offer->id}/accept");
    }

    private function decline(User $user, IncidentOffer $offer)
    {
        return $this->as($user)->postJson("/api/offers/{$offer->id}/decline");
    }

    private function pending(Incident $incident): IncidentOffer
    {
        return $incident->offers()->where('status', 'pending')->sole();
    }

    public function test_an_sos_is_offered_to_the_nearest_responder_wherever_they_asked_from(): void
    {
        $this->checkIn($far = $this->responder(), self::FAR)->assertOk();
        $this->checkIn($near = $this->responder(), self::NEAR)->assertOk();
        $unknown = $this->responder();

        $incident = $this->sos();

        $this->assertSame($near->id, $this->pending($incident)->responder_id);
        $this->assertSame('reported', $incident->refresh()->status);
        $this->assertNotAssigned($incident, $near);
        Event::assertDispatched(OfferChanged::class, fn ($event) => $event->responderId === $near->id
            && $event->offer['incident']['id'] === $incident->id);

        $offer = $this->checkIn($near)->assertJsonPath('offer.incident.id', $incident->id)->json('offer');
        $this->assertEqualsWithDelta($incident->distanceTo(...self::NEAR), $offer['distance_km'], 0.001);
        $this->checkIn($far)->assertJsonPath('offer', null);
        $this->checkIn($unknown)->assertJsonPath('offer', null);
    }

    public function test_a_responder_whose_location_is_unknown_is_asked_last(): void
    {
        $unknown = $this->responder();
        $this->checkIn($far = $this->responder(), self::FAR);

        $offer = $this->pending($incident = $this->sos());
        $this->assertSame($far->id, $offer->responder_id);

        $this->decline($far, $offer)->assertOk();
        $this->assertSame($unknown->id, $this->pending($incident)->responder_id);
    }

    public function test_help_is_promised_only_once_someone_accepts(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();
        $incident = $this->sos($patient);

        $this->as($patient)->getJson('/api/rescue/active')
            ->assertJsonPath('has_active_rescue', false)
            ->assertJsonPath('waiting_sos.incident_id', $incident->id);

        $this->accept($responder, $offer = $this->pending($incident))->assertOk()
            ->assertJsonPath('incident.status', 'acknowledged');

        $this->assertAssignment($incident, $responder, 'assigned');
        $this->assertSame('accepted', $offer->refresh()->status);
        $this->as($patient)->getJson('/api/rescue/active')
            ->assertJsonPath('data.responder.id', $responder->id);
    }

    public function test_pressing_accept_twice_is_harmless(): void
    {
        $responder = $this->responder();
        $offer = $this->pending($incident = $this->sos());

        $this->accept($responder, $offer)->assertOk();
        $this->accept($responder, $offer)->assertOk();

        $this->assertSame(1, $incident->assignments()->count());
    }

    public function test_an_unanswered_offer_goes_to_the_next_responder_after_a_minute(): void
    {
        $this->checkIn($near = $this->responder(), self::NEAR);
        $this->checkIn($far = $this->responder(), self::FAR);
        $offer = $this->pending($incident = $this->sos());

        $this->travel(55)->seconds();
        $this->checkIn($far)->assertJsonPath('offer', null);
        $this->assertSame('pending', $offer->refresh()->status);

        $this->travel(6)->seconds();
        $this->checkIn($far)->assertJsonPath('offer.incident.id', $incident->id);
        $this->assertSame('expired', $offer->refresh()->status);
        $this->accept($near, $offer)->assertConflict();
        $this->assertNotAssigned($incident, $near);
    }

    public function test_someone_who_did_not_answer_is_asked_again_when_nobody_else_is_left(): void
    {
        $only = $this->responder();
        $incident = $this->sos();

        $this->travel(61)->seconds();

        $this->checkIn($only)->assertJsonPath('offer.incident.id', $incident->id);
        $this->assertSame(2, $incident->offers()->count());
    }

    public function test_someone_who_declined_is_not_asked_again(): void
    {
        $only = $this->responder();
        $incident = $this->sos();

        $this->decline($only, $this->pending($incident))->assertOk();
        $this->travel(61)->seconds();

        $this->checkIn($only)->assertJsonPath('offer', null);
        $this->assertSame(1, $incident->offers()->count());
    }

    public function test_only_the_person_asked_can_answer(): void
    {
        $this->responder();
        $offer = $this->pending($this->sos());
        $other = $this->responder();

        $this->accept($other, $offer)->assertForbidden();
        $this->decline($other, $offer)->assertForbidden();
        $this->assertSame('pending', $offer->refresh()->status);
    }

    public function test_busy_offline_and_off_duty_responders_are_not_asked(): void
    {
        $this->assigned($this->incident(['status' => 'on_scene']), $this->responder(), 'on_scene');
        $this->delivery($this->responder());
        $this->takeOffline($this->responder());
        $this->responder([], 'Off Duty');

        $this->assertSame(0, $this->sos()->offers()->count());
    }

    public function test_a_responder_has_one_offer_at_a_time(): void
    {
        $this->responder();
        $first = $this->sos();
        $second = $this->sos();

        $this->assertSame(1, $first->offers()->count());
        $this->assertSame(0, $second->offers()->count());
    }

    public function test_several_needed_responders_are_asked_at_once(): void
    {
        $responders = [$this->responder(), $this->responder(), $this->responder()];
        $incident = $this->incident(['responders_required' => 2]);

        $this->checkIn($responders[0]);

        $this->assertSame(2, $incident->offers()->where('status', 'pending')->count());
    }

    public function test_a_full_incident_is_not_offered_to_anyone_else(): void
    {
        $full = $this->incident(['status' => 'acknowledged']);
        $this->assigned($full, $this->responder());
        $waiting = $this->incident();

        $this->checkIn($this->responder())->assertJsonPath('offer.incident.id', $waiting->id);
        $this->checkIn($this->responder())->assertJsonPath('offer', null);
    }

    public function test_the_incident_that_has_waited_longest_is_offered_first(): void
    {
        $this->incident(['latlng' => implode(',', self::NEAR)]);
        $older = $this->incident(['latlng' => implode(',', self::FAR)]);
        Incident::whereKey($older->id)->toBase()->update(['created_at' => now()->subMinutes(5)]);

        $this->checkIn($this->responder(), self::NEAR)->assertJsonPath('offer.incident.id', $older->id);
    }

    public function test_admins_are_alerted_once_and_the_sos_is_offered_when_someone_comes_online(): void
    {
        $incident = $this->sos();
        $this->checkIn($admin = $this->user('admin'));

        $this->as($admin)->getJson("/api/incidents/{$incident->id}")->assertJsonPath('needs_dispatcher', true);
        $this->assertSame(1, $incident->statusUpdates()->where('notes', 'like', 'No responder is available%')->count());
        Event::assertDispatched(IncidentUpdated::class, fn ($event) => $event->broadcastWith()['incident']['needs_dispatcher']);

        $responder = $this->responder();
        $this->takeOffline($responder);
        $this->checkIn($responder)->assertJsonPath('offer.incident.id', $incident->id);
        $this->as($admin)->getJson("/api/incidents/{$incident->id}")
            ->assertJsonPath('needs_dispatcher', false)
            ->assertJsonPath('pending_offers.0.responder.id', $responder->id);
    }

    public function test_finishing_an_incident_brings_the_next_offer(): void
    {
        $responder = $this->responder();
        $current = $this->incident(['status' => 'on_scene']);
        $this->assigned($current, $responder, 'on_scene');
        $waiting = $this->sos();

        $this->as($responder)->postJson("/api/incidents/{$current->id}/status", ['status' => 'resolved'])->assertOk();

        $this->assertSame($responder->id, $this->pending($waiting)->responder_id);
    }

    public function test_withdrawing_brings_a_replacement_but_not_the_same_person(): void
    {
        $leaving = $this->responder();
        $incident = $this->incident(['status' => 'en_route']);
        $this->assigned($incident, $leaving, 'en_route');
        $next = $this->responder();
        $this->checkIn($leaving, self::NEAR);

        $this->as($leaving)->postJson("/api/incidents/{$incident->id}/withdraw", ['reason' => 'Flat tyre'])->assertOk();

        $this->assertSame($next->id, $this->pending($incident)->responder_id);

        // They can still choose it themselves.
        $this->postJson("/api/incidents/{$incident->id}/assign")->assertOk();
    }

    public function test_joining_by_hand_ends_the_offer_to_somebody_else(): void
    {
        $this->responder();
        $offer = $this->pending($incident = $this->sos());

        $this->as($this->responder())->postJson("/api/incidents/{$incident->id}/assign")->assertOk();

        $this->assertSame('cancelled', $offer->refresh()->status);
        Event::assertDispatched(OfferChanged::class, fn ($event) => $event->responderId === $offer->responder_id
            && $event->offer === null);
    }

    public function test_an_incident_left_open_long_ago_is_not_offered(): void
    {
        $incident = $this->incident();
        Incident::whereKey($incident->id)->toBase()->update(['updated_at' => now()->subHours(13)]);

        $this->checkIn($this->responder())->assertJsonPath('offer', null);
    }

    public function test_it_waits_briefly_for_the_patients_location(): void
    {
        $patient = $this->user('patient');
        $this->checkIn($this->responder(), self::NEAR);
        $this->checkIn($quezon = $this->responder(), self::FAR);
        $press = ['triggered_at' => '2026-12-22T01:00:00Z'];

        $this->as($patient)->postJson('/api/sos', $press)->assertCreated();
        $incident = Incident::sole();
        $this->assertSame(0, $incident->offers()->count());

        $this->postJson('/api/sos', $press + ['latitude' => self::FAR[0], 'longitude' => self::FAR[1]])->assertCreated();
        $this->assertSame($quezon->id, $this->pending($incident)->responder_id);
    }

    public function test_it_does_not_wait_when_the_location_cannot_be_found(): void
    {
        $patient = $this->user('patient');
        $responder = $this->responder();
        $press = ['triggered_at' => '2026-12-22T01:00:00Z'];
        $this->as($patient)->postJson('/api/sos', $press)->assertCreated();

        $this->postJson('/api/sos', $press + ['location_error' => 'Permission denied'])->assertCreated();

        $this->assertSame($responder->id, $this->pending(Incident::sole())->responder_id);
    }

    public function test_an_sos_whose_location_never_comes_is_offered_soon_anyway(): void
    {
        $responder = $this->responder();
        $this->as($this->user('patient'))->postJson('/api/sos')->assertCreated();

        $this->travel(16)->seconds();

        $this->checkIn($responder)->assertJsonPath('offer.incident.id', Incident::sole()->id);
    }

    public function test_an_admins_pick_must_accept_and_replaces_the_automatic_offer(): void
    {
        $this->checkIn($nearest = $this->responder(), self::NEAR);
        $automatic = $this->pending($incident = $this->sos());
        $chosen = $this->responder();

        $this->as($this->user('admin'))
            ->postJson("/api/incidents/{$incident->id}/assign", ['responder_id' => $chosen->id])
            ->assertOk()
            ->assertJsonPath('offer.responder.id', $chosen->id);

        $this->assertSame('cancelled', $automatic->refresh()->status);
        $this->assertNotAssigned($incident, $chosen);
        $this->accept($chosen, $this->pending($incident))->assertOk();
        $this->assertAssignment($incident, $chosen, 'assigned');
        $this->assertNotAssigned($incident, $nearest);
    }

    public function test_an_admin_sees_who_could_go_and_why_the_others_cannot(): void
    {
        $this->checkIn($near = $this->responder(['name' => 'Near']), self::NEAR);
        $this->checkIn($far = $this->responder(['name' => 'Far']), self::FAR);
        $busy = $this->responder(['name' => 'Busy']);
        $this->assigned($this->incident(['status' => 'en_route']), $busy, 'en_route');
        $this->responder(['name' => 'Off'], 'Off Duty');

        $incident = $this->sos();
        $this->decline($near, $this->pending($incident))->assertOk();

        $admin = $this->user('admin');
        $choices = $this->as($admin)->getJson("/api/incidents/{$incident->id}/responders")->assertOk()->json('responders');

        $this->assertSame(
            [['Near', 'free', 'declined'], ['Far', 'asked', null], ['Busy', 'on_incident', null], ['Off', 'away', null]],
            array_map(fn ($choice) => [$choice['name'], $choice['state'], $choice['answer']], $choices)
        );
        $this->assertSame('09170000000', $choices[2]['phone']);
        $this->assertNotNull($choices[0]['distance_km']);
        $this->assertNull($choices[2]['distance_km']);

        $this->as($far)->getJson("/api/incidents/{$incident->id}/responders")->assertForbidden();
        $this->as($this->user('patient'))->getJson("/api/incidents/{$incident->id}/responders")->assertForbidden();

        $this->decline($far, $this->pending($incident))->assertOk();
        $this->as($admin)->postJson("/api/incidents/{$incident->id}/assign", ['responder_id' => $near->id])->assertOk();
        $this->decline($near, $this->pending($incident))->assertOk();
        $this->as($admin)->getJson('/api/incidents')
            ->assertJsonFragment(['id' => $incident->id, 'needs_dispatcher' => true, 'declined_by' => 2]);

        $this->travel(13)->hours();
        $this->assertFalse($incident->refresh()->needsDispatcher());
    }

    public function test_only_the_latest_location_is_kept_and_only_while_on_duty(): void
    {
        $responder = $this->responder();
        $key = "responder_current_location:{$responder->id}";

        $this->checkIn($responder, self::FAR)->assertJsonPath('share_location', true);
        $this->checkIn($responder, self::NEAR);
        $this->assertSame(self::NEAR[0], Cache::get($key)['latitude']);

        $this->travel(6)->minutes();
        $this->assertNull(Cache::get($key));

        $this->checkIn($responder, self::NEAR);
        $this->as($responder)->postJson('/api/presence/offline')->assertOk();
        $this->assertNull(Cache::get($key));

        $this->checkIn($off = $this->responder([], 'Off Duty'), self::NEAR)->assertJsonPath('share_location', false);
        $this->assertNull(Cache::get("responder_current_location:{$off->id}"));

        $this->checkIn($patient = $this->user('patient'), self::NEAR);
        $this->assertNull(Cache::get("responder_current_location:{$patient->id}"));
    }

    public function test_an_unusable_location_does_not_stop_a_check_in(): void
    {
        $responder = $this->responder();
        $this->takeOffline($responder);

        $this->as($responder)->postJson('/api/presence/heartbeat', ['latitude' => 'x', 'longitude' => 900])->assertOk();

        $this->assertTrue($responder->isPresenceOnline());
    }
}
