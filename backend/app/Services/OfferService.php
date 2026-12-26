<?php

namespace App\Services;

use App\Events\IncidentUpdated;
use App\Events\OfferChanged;
use App\Exceptions\DispatchRefused;
use App\Http\Resources\IncidentOfferResource;
use App\Models\Incident;
use App\Models\IncidentOffer;
use App\Models\IncidentResponderAssignment as Assignment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Decides who is asked to take an incident, and handles their answer.
 *
 * The nearest free responder is asked first and has 60 seconds. Accepting puts them on the incident
 * through DispatchService. Nothing runs in the background: call sweep() after anything that could
 * change who is needed or free. Open apps also trigger it every 30 seconds.
 */
class OfferService
{
    private const SECONDS_TO_ANSWER = 60;

    /** How long to wait for the patient's phone to find its position before choosing without it. */
    private const SECONDS_FOR_LOCATION = 15;

    /** Any fixed number: it names the database lock that lets one sweep run at a time. */
    private const LOCK = 7304201;

    public function __construct(private DispatchService $dispatch, private ResponderLocations $locations)
    {
    }

    /**
     * Ends offers that ran out or are no longer needed, then offers every waiting incident.
     *
     * Never throws: whatever called this has already been saved and must not fail because of it.
     *
     * @param bool $wait false to skip when another sweep is already running
     */
    public function sweep(bool $wait = true): void
    {
        try {
            [$made, $ended, $alerts] = DB::transaction(function () use ($wait) {
                if (!$this->lock($wait)) {
                    return [[], [], []];
                }

                IncidentOffer::query()->pending()->where('expires_at', '<=', now())->update(['status' => IncidentOffer::EXPIRED]);
                $ended = $this->cancelUnneeded();

                [$made, $alerts] = $this->offerWaiting();

                return [$made, $ended, $alerts];
            }, 3);
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        foreach ($ended as $offer) {
            $this->tell($offer->responder_id, null);
        }
        foreach ($made as $offer) {
            $this->tell($offer->responder_id, $offer);
        }
        foreach ($alerts as $incident) {
            $this->send(new IncidentUpdated($incident->refresh()));
        }
    }

    /** An admin chooses who to ask. Takes the place of an automatic offer when there is no room for both. */
    public function offer(Incident $incident, User $responder, User $by): IncidentOffer
    {
        if ($by->role !== 'admin') {
            throw new AuthorizationException('Only an admin can choose somebody else.');
        }

        [$offer, $replaced] = DB::transaction(function () use ($incident, $responder, $by) {
            $this->lock();

            $responder = User::with('responder')->findOrFail($responder->id);
            $incident = Incident::findOrFail($incident->id);
            $this->dispatch->ensureAssignable($incident, $responder);

            if ($current = $responder->offers()->pending()->first()) {
                if ($current->incident_id !== $incident->id) {
                    throw new DispatchRefused('This responder is being asked about another incident.');
                }

                return [$current, null];
            }

            $replaced = null;
            $wanted = $incident->respondersWanted();
            if ($wanted === 0) {
                throw new DispatchRefused('This incident does not need more responders.');
            }
            if ($incident->offers()->pending()->count() >= $wanted) {
                $replaced = $incident->offers()->pending()->whereNull('offered_by')->latest('id')->first()
                    ?? throw new DispatchRefused('Another responder has already been chosen and has not answered yet.');
                $replaced->finish(IncidentOffer::CANCELLED);
            }

            return [$this->make($incident, $responder, $by), $replaced];
        }, 3);

        if ($replaced) {
            $this->tell($replaced->responder_id, null);
        }
        $this->tell($offer->responder_id, $offer);

        return $offer->load('responder');
    }

    /**
     * The responder a patient is already messaging is asked first, unless somebody has been asked.
     * Never throws: the SOS is already saved, and the sweep finds somebody else.
     */
    public function offerToContact(Incident $incident, User $contact): void
    {
        try {
            $offer = DB::transaction(function () use ($incident, $contact) {
                $this->lock();
                $this->dispatch->ensureAssignable($incident, $contact);

                $unwanted = $incident->activeAssignments()->exists()
                    || $incident->offers()->pending()->exists()
                    || $contact->offers()->pending()->exists()
                    || $incident->offers()->where('responder_id', $contact->id)->exists()
                    || $incident->assignments()->withdrawn()->where('responder_id', $contact->id)->exists();

                return $unwanted ? null : $this->make($incident, $contact);
            }, 3);
        } catch (DispatchRefused) {
            return;
        } catch (\Throwable $e) {
            report($e);

            return;
        }

        if ($offer) {
            $this->tell($contact->id, $offer);
        }
    }

    public function accept(IncidentOffer $offer, User $responder): Assignment
    {
        $this->ensureAsked($offer, $responder);

        // A second tap finds the offer accepted already, and assign() then returns what the first one did.
        $fresh = $offer->finish(IncidentOffer::ACCEPTED);
        if (!$fresh && $offer->status !== IncidentOffer::ACCEPTED) {
            throw new DispatchRefused('This offer has ended.');
        }

        if ($offer->incident->assignments()->withdrawn()->where('responder_id', $responder->id)->exists() && !$fresh) {
            throw new DispatchRefused('You have already left this incident.');
        }

        try {
            return $this->dispatch->assign($offer->incident, $responder, 'Accepted the request.');
        } catch (DispatchRefused $refused) {
            if ($fresh) {
                $offer->update(['status' => IncidentOffer::CANCELLED]);
            }

            throw $refused;
        } finally {
            $this->sweep();
        }
    }

    public function decline(IncidentOffer $offer, User $responder): void
    {
        $this->ensureAsked($offer, $responder);
        $offer->finish(IncidentOffer::DECLINED);
        $this->sweep();
    }

    public function pendingFor(User $responder): ?IncidentOffer
    {
        return $responder->offers()->pending()->where('expires_at', '>', now())->with('incident.assignments.responder:id,name')->first();
    }

    /**
     * Everyone an admin could ask or phone about an incident. Those who can be asked come first,
     * nearest first; then those who are busy, then those who are off duty or have the app closed.
     *
     * @return list<array{id: int, name: string, phone: string|null, state: string, answer: string|null, distance_km: float|null}>
     *   state: free, asked, asked_elsewhere, on_incident, on_delivery or away
     *   answer: declined, no_answer or left, when this person has already been asked about it
     */
    public function choices(Incident $incident): array
    {
        $offers = $incident->offers()->oldest('id')->get()->keyBy('responder_id');
        $left = $incident->assignments()->withdrawn()->pluck('responder_id');

        return User::with('responder')
            ->where('role', 'responder')
            ->where('is_active', true)
            ->get()
            ->map(function (User $responder) use ($incident, $offers, $left) {
                $at = $this->locations->of($responder);

                return [
                    'id' => $responder->id,
                    'name' => $responder->name,
                    'phone' => $responder->phone ?: $responder->responder?->contact_number,
                    'state' => $this->stateOf($responder, $incident),
                    'answer' => match (true) {
                        $left->contains($responder->id) => 'left',
                        $offers->get($responder->id)?->status === IncidentOffer::DECLINED => 'declined',
                        $offers->get($responder->id)?->status === IncidentOffer::EXPIRED => 'no_answer',
                        default => null,
                    },
                    'distance_km' => $at ? $incident->distanceTo($at['latitude'], $at['longitude']) : null,
                ];
            })
            ->sortBy(fn (array $choice) => [
                array_search($choice['state'], ['free', 'asked', 'asked_elsewhere', 'on_incident', 'on_delivery', 'away'], true),
                $choice['answer'] === null ? 0 : 1,
                $choice['distance_km'] ?? INF,
                $choice['name'],
            ])
            ->values()
            ->all();
    }

    private function stateOf(User $responder, Incident $incident): string
    {
        if (!$responder->isResponderAvailable()) {
            return 'away';
        }
        if ($this->dispatch->currentAssignment($responder)) {
            return 'on_incident';
        }
        if ($this->dispatch->isBusy($responder)) {
            return 'on_delivery';
        }

        $pending = $responder->offers()->pending()->where('expires_at', '>', now())->first();

        return match ($pending?->incident_id) {
            null => 'free',
            $incident->id => 'asked',
            default => 'asked_elsewhere',
        };
    }

    /** @return array{0: list<IncidentOffer>, 1: list<Incident>} the offers made, and the incidents nobody can take */
    private function offerWaiting(): array
    {
        $made = $alerts = [];
        $free = null;

        $waiting = Incident::query()
            ->open()
            ->recentlyActive()
            ->oldest('created_at')
            ->oldest('id')
            ->get();

        foreach ($waiting as $incident) {
            $asked = $incident->offers()->pending()->count();
            $needed = $incident->respondersWanted() - $asked;
            if ($needed <= 0 || $this->locationIsComing($incident)) {
                continue;
            }

            $free ??= $this->dispatch->freeResponders()
                ->reject(fn (User $responder) => $responder->offers()->pending()->exists());

            $chosen = $this->nearestFirst($incident, $free)->take($needed);
            $free = $free->diff($chosen);
            foreach ($chosen as $responder) {
                $made[] = $this->make($incident, $responder);
            }

            if ($chosen->isNotEmpty()) {
                $this->markAlerted($incident, false);
            } elseif (!$asked && !$incident->dispatch_alerted_at) {
                $this->markAlerted($incident, true);
                $incident->statusUpdates()->create([
                    'status' => $incident->status,
                    'notes' => $incident->status === Incident::STATUS_REPORTED
                        ? 'No responder is available right now. Admins have been alerted.'
                        : 'Nobody else is free right now. Admins have been alerted.',
                ]);
                $alerts[] = $incident;
            }
        }

        return [$made, $alerts];
    }

    /** @param Collection<int, User> $free */
    private function nearestFirst(Incident $incident, Collection $free): Collection
    {
        $offers = $incident->offers()->get()->groupBy('responder_id');
        $left = $incident->assignments()->withdrawn()->pluck('responder_id');

        return $free
            ->reject(fn (User $responder) => $left->contains($responder->id)
                || $offers->get($responder->id)?->contains('status', IncidentOffer::DECLINED))
            ->sortBy(function (User $responder) use ($incident, $offers) {
                $at = $this->locations->of($responder);

                return [
                    // Someone who did not answer is asked again only after everybody else.
                    $offers->get($responder->id)?->where('status', IncidentOffer::EXPIRED)->count() ?? 0,
                    ($at ? $incident->distanceTo($at['latitude'], $at['longitude']) : null) ?? INF,
                    $responder->id,
                ];
            })
            ->values();
    }

    /** @return list<IncidentOffer> */
    private function cancelUnneeded(): array
    {
        $ended = [];
        $left = [];

        $pending = IncidentOffer::query()->pending()->with(['incident', 'responder.responder'])->oldest('id')->get();
        foreach ($pending as $offer) {
            $left[$offer->incident_id] ??= $offer->incident->respondersWanted();

            if ($left[$offer->incident_id] > 0
                && $offer->responder->isResponderAvailable()
                && !$this->dispatch->isBusy($offer->responder)) {
                $left[$offer->incident_id]--;
            } elseif ($offer->finish(IncidentOffer::CANCELLED)) {
                $ended[] = $offer;
            }
        }

        return $ended;
    }

    private function make(Incident $incident, User $responder, ?User $by = null): IncidentOffer
    {
        return $incident->offers()->create([
            'responder_id' => $responder->id,
            'offered_by' => $by?->id,
            'status' => IncidentOffer::PENDING,
            'expires_at' => now()->addSeconds(self::SECONDS_TO_ANSWER),
        ]);
    }

    private function locationIsComing(Incident $incident): bool
    {
        return ($incident->metadata['awaiting_location'] ?? false)
            && $incident->created_at->gt(now()->subSeconds(self::SECONDS_FOR_LOCATION));
    }

    /** Leaves updated_at alone: this must not make an abandoned incident look active. */
    private function markAlerted(Incident $incident, bool $alerted): void
    {
        Incident::whereKey($incident->id)->toBase()->update(['dispatch_alerted_at' => $alerted ? now() : null]);
    }

    private function ensureAsked(IncidentOffer $offer, User $user): void
    {
        if ($offer->responder_id !== $user->id) {
            throw new AuthorizationException('This request was sent to somebody else.');
        }
    }

    private function lock(bool $wait = true): bool
    {
        if ($wait) {
            DB::select('select pg_advisory_xact_lock(?)', [self::LOCK]);

            return true;
        }

        return (bool) DB::selectOne('select pg_try_advisory_xact_lock(?) as locked', [self::LOCK])->locked;
    }

    private function tell(int $responderId, ?IncidentOffer $offer): void
    {
        $this->send(new OfferChanged(
            $responderId,
            $offer ? (new IncidentOfferResource($offer->load('incident.assignments.responder:id,name')))->resolve() : null
        ));
    }

    private function send(object $event): void
    {
        try {
            broadcast($event);
        } catch (\Throwable $e) {
            // Already saved. Open apps also learn of it at their next check-in.
            report($e);
        }
    }
}
