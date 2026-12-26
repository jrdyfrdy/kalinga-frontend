<?php

namespace App\Services;

use App\Events\IncidentUpdated;
use App\Exceptions\DispatchRefused;
use App\Models\AllocationVehicle;
use App\Models\Conversation;
use App\Models\Incident;
use App\Models\IncidentResponderAssignment as Assignment;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * The only place that puts responders on incidents, takes them off, or changes an incident's stage.
 *
 * Each change is written to the incident's timeline and sent to everyone watching. A change the
 * rules do not allow throws DispatchRefused; one this person may never make throws
 * AuthorizationException. Either way nothing is saved.
 */
class DispatchService
{
    private const MOST_RESPONDERS = 20;

    /** The order a response goes through. Cancelling stands outside it. */
    private const STAGES = [
        Incident::STATUS_REPORTED,
        Incident::STATUS_ACKNOWLEDGED,
        Incident::STATUS_EN_ROUTE,
        Incident::STATUS_ON_SCENE,
        Incident::STATUS_TRANSPORTING,
        Incident::STATUS_RESOLVED,
    ];

    /** Put a responder on an incident, because they accepted it or joined by hand. Someone already on it stays as they are. */
    public function assign(Incident $incident, User $responder, ?string $notes = null): Assignment
    {
        $assignment = $this->change(function () use ($incident, $responder, $notes) {
            // Locked, so that two incidents cannot take the same responder at the same moment.
            $responder = User::with('responder')->whereKey($responder->id)->lockForUpdate()->firstOrFail();
            $incident = $this->lock($incident);

            $active = $incident->activeAssignments()->get();
            if ($incident->isOpen() && $current = $active->firstWhere('responder_id', $responder->id)) {
                return [$incident, $current, false];
            }

            $this->refuseUnlessAssignable($incident, $responder, $active->count());

            $assignment = $incident->assignments()->updateOrCreate(
                ['responder_id' => $responder->id],
                [
                    'status' => Assignment::STATUS_ASSIGNED,
                    'assigned_at' => now(),
                    'completed_at' => null,
                    'withdrawn_at' => null,
                    'last_contact_at' => now(),
                    'contact_alerted_at' => null,
                ],
            );

            if ($active->isEmpty()) {
                $incident->assigned_responder_id = $responder->id;
                $incident->assigned_at = now();
                $incident->conversation_id = $this->chatWith($incident, $responder);
            }
            $incident->status = $incident->furthestAssignment()->stage();
            if ($incident->respondersWanted() === 0) {
                $this->clearSupport($incident);
            }
            $incident->save();

            $this->log($incident, $responder, $notes ?? 'Joined the response.');

            return [$incident, $assignment, true];
        });

        return $assignment->load('responder');
    }

    /**
     * Records how far a responder has got, closes an incident, or reopens it.
     *
     * A responder moves only themselves, and the incident's stage is the furthest of everyone on it.
     * An admin moves the incident, and the responders' progress follows. Closing ends it for everyone.
     *
     * @param bool $reliesOnSafeReport refuse this if the patient has since said that they still need help
     */
    public function changeStatus(
        Incident $incident,
        User $by,
        string $status,
        ?string $notes = null,
        bool $reliesOnSafeReport = false
    ): Incident {
        return $this->change(function () use ($incident, $by, $status, $notes, $reliesOnSafeReport) {
            $incident = $this->lock($incident);
            $own = $this->ensureMayChange($incident, $by);
            if ($reliesOnSafeReport && $incident->isOpen() && $incident->safe_report === null) {
                throw new DispatchRefused('The patient has just said that they still need help.');
            }

            $progress = Assignment::progressAt($status);
            $from = $own?->stage() ?? $incident->status;
            $changed = $status !== $from;
            if ($changed) {
                $this->refuseUnlessAllowed($incident, $from, $status, $by, $notes);

                $wasOpen = $incident->isOpen();
                if ($progress === null) {
                    $incident->status = $status;
                } else {
                    $own ? $own->update(['status' => $progress]) : $this->moveEveryone($incident, $progress);
                    $incident->status = $incident->furthestAssignment()->stage();
                }

                // A conversation is closed with its incident and comes back if the incident does.
                if ($wasOpen !== $incident->isOpen()) {
                    $incident->completed_at = $incident->isOpen() ? null : now();
                    $this->archiveChat($incident, !$incident->isOpen());
                    if ($incident->isOpen()) {
                        $incident->clearSafeReport();
                    }
                }
                if ($status === Incident::STATUS_REPORTED) {
                    $this->backToWaiting($incident);
                }
            }

            $incident->save();

            if (!$incident->isOpen()) {
                $this->endAssignments($incident);
            }

            if ($changed || $notes !== null) {
                $this->log($incident, $by, $notes, $status);
            }

            return [$incident, $incident, true];
        });
    }

    /** A responder leaves an incident they are on. With nobody left, it goes back to waiting. */
    public function withdraw(Incident $incident, User $responder, string $reason): Incident
    {
        return $this->change(function () use ($incident, $responder, $reason) {
            $incident = $this->lock($incident);
            $own = $incident->assignments()->where('responder_id', $responder->id)->first();

            if (!$own || ($incident->isOpen() && !$own->isActive())) {
                throw new AuthorizationException('You are not on this incident.');
            }
            if (!$incident->isOpen()) {
                throw new DispatchRefused("This incident is already {$incident->status}.");
            }

            $stage = $own->stage();
            $own->update(['status' => Assignment::STATUS_CANCELLED, 'withdrawn_at' => now()]);
            $this->carryOnWithout($incident, $responder);
            // Whoever replaces them is told why, unless there already is a request.
            if ($incident->isOpen() && $incident->status !== Incident::STATUS_REPORTED && !$incident->support_requested_at) {
                $incident->support_requested_at = now();
                $incident->support_note = "Replaces {$responder->name}, who left: {$reason}";
            }
            $incident->save();

            $this->log($incident, $responder, "Withdrew: {$reason}", $incident->status === Incident::STATUS_REPORTED ? null : $stage);

            return [$incident, $incident, true];
        });
    }

    /** A responder's own part is over while others carry on. Nobody is sent in their place. */
    public function finish(Incident $incident, User $responder): Incident
    {
        return $this->change(function () use ($incident, $responder) {
            $incident = $this->lock($incident);
            $own = $incident->assignments()->where('responder_id', $responder->id)->first();

            if (!$own || ($incident->isOpen() && !$own->isActive())) {
                throw new AuthorizationException('You are not on this incident.');
            }
            if (!$incident->isOpen()) {
                throw new DispatchRefused("This incident is already {$incident->status}.");
            }
            if ($incident->activeAssignments()->count() === 1) {
                throw new DispatchRefused('You are the last one on this incident. Mark it as resolved instead.');
            }

            $stage = $own->stage();
            $own->update(['status' => Assignment::STATUS_COMPLETED, 'completed_at' => now()]);
            $incident->responders_required = max(1, $incident->responders_required - 1);
            $this->carryOnWithout($incident, $responder);
            $incident->save();

            $this->log($incident, $responder, 'Finished their part.', $stage);

            return [$incident, $incident, true];
        });
    }

    /** Calls for this many more responders. Asking again replaces the number. */
    public function requestSupport(Incident $incident, User $by, int $more, ?string $note = null): Incident
    {
        return $this->change(function () use ($incident, $by, $more, $note) {
            $incident = $this->lock($incident);
            $this->ensureMayChange($incident, $by);

            $active = $incident->activeAssignments()->count();
            if (!$incident->isOpen()) {
                throw new DispatchRefused("This incident is already {$incident->status}.");
            }
            if ($active === 0) {
                throw new DispatchRefused('Nobody is on this incident yet. A responder is still being looked for.');
            }

            $incident->responders_required = min(self::MOST_RESPONDERS, $active + $more);
            $incident->support_requested_at = now();
            $incident->support_note = $note;
            $incident->dispatch_alerted_at = null;
            $incident->save();

            $people = $more === 1 ? 'another responder' : "{$more} more responders";
            $this->log($incident, $by, "Asked for {$people}".($note === null ? '.' : ": {$note}"));

            return [$incident, $incident, true];
        });
    }

    /** Those already on the incident are enough. */
    public function cancelSupport(Incident $incident, User $by): Incident
    {
        return $this->change(function () use ($incident, $by) {
            $incident = $this->lock($incident);
            $this->ensureMayChange($incident, $by);

            if ($incident->status === Incident::STATUS_REPORTED || $incident->respondersWanted() === 0) {
                return [$incident, $incident, false];
            }

            $incident->responders_required = $incident->activeAssignments()->count();
            $this->clearSupport($incident);
            $incident->save();

            $this->log($incident, $by, 'No more responders are needed.');

            return [$incident, $incident, true];
        });
    }

    /**
     * Everyone who could be sent somewhere right now.
     *
     * @return Collection<int, User>
     */
    public function freeResponders(): Collection
    {
        return User::with('responder')
            ->where('role', 'responder')
            ->where('is_active', true)
            ->get()
            ->filter(fn (User $responder) => $responder->isResponderAvailable() && !$this->isBusy($responder))
            ->values();
    }

    /** Refuses when this responder could not be put on this incident now. */
    public function ensureAssignable(Incident $incident, User $responder): void
    {
        $this->refuseUnlessAssignable($incident, $responder, $incident->activeAssignments()->count());
    }

    private function ensureOnDuty(User $responder): void
    {
        if (!$responder->isResponderAvailable()) {
            throw new DispatchRefused('Responder is not online or available.');
        }
    }

    private function ensureFree(User $responder): void
    {
        if ($current = $this->currentAssignment($responder)) {
            throw new DispatchRefused("This responder is already on incident #{$current->incident_id}.");
        }
        if ($this->isOnDelivery($responder)) {
            throw new DispatchRefused('This responder is on a supply delivery.');
        }
    }

    /** Busy means on an open incident or a supply delivery, whatever their duty status says. */
    public function isBusy(User $responder): bool
    {
        return $this->currentAssignment($responder) !== null || $this->isOnDelivery($responder);
    }

    public function currentAssignment(User $responder): ?Assignment
    {
        return $responder->responderAssignments()
            ->active()
            // Older versions closed incidents without ending everyone's assignment.
            ->whereHas('incident', fn ($incident) => $incident->open())
            ->with('incident')
            ->latest('assigned_at')
            ->first();
    }

    /** One route that finishes a delivery updates only the supply request, so both are checked. */
    private function isOnDelivery(User $responder): bool
    {
        return AllocationVehicle::query()
            ->whereHas('responder', fn ($profile) => $profile->where('user_id', $responder->id))
            ->whereHas('allocation', fn ($delivery) => $delivery
                ->whereNotIn('status', ['delivered', 'verified', 'failed', 'cancelled'])
                ->whereHas('request', fn ($request) => $request
                    ->whereNotIn('status', ['delivered', 'verified', 'failed', 'rejected'])))
            ->exists();
    }

    private function refuseUnlessAssignable(Incident $incident, User $responder, int $alreadyOnIt): void
    {
        if (!$incident->isOpen()) {
            throw new DispatchRefused("This incident is already {$incident->status}.");
        }
        $this->ensureOnDuty($responder);
        $this->ensureFree($responder);
        if ($incident->responders_required > 0 && $alreadyOnIt >= $incident->responders_required) {
            throw new DispatchRefused('Incident already has the required number of responders.');
        }
    }

    /** @return Assignment|null their own place on the incident, or null for an admin who is not on it */
    private function ensureMayChange(Incident $incident, User $by): ?Assignment
    {
        $own = $incident->assignments()->where('responder_id', $by->id)->first();

        if ($by->role !== 'admin' && (!$own || ($incident->isOpen() && !$own->isActive()))) {
            throw new AuthorizationException('Only the responders on this incident and admins can update it.');
        }

        return $incident->isOpen() && $own?->isActive() ? $own : null;
    }

    /** @param string $from the incident's stage, or this responder's own progress */
    private function refuseUnlessAllowed(Incident $incident, string $from, string $to, User $by, ?string $notes): void
    {
        if (!$incident->isOpen()) {
            if ($by->role !== 'admin' || $to !== Incident::STATUS_REPORTED) {
                throw new DispatchRefused("This incident is already {$from}. An admin can reopen it.");
            }
            if ($notes === null) {
                throw new DispatchRefused('Add a note saying why this incident is being reopened.');
            }

            return;
        }

        // Anyone who may change an incident may close it at any stage.
        if (in_array($to, [Incident::STATUS_RESOLVED, Incident::STATUS_CANCELLED], true)) {
            return;
        }

        $somebodyOnIt = $incident->activeAssignments()->exists();

        if ($to === Incident::STATUS_REPORTED) {
            if ($somebodyOnIt) {
                throw new DispatchRefused('Someone is on this incident. It goes back to waiting when they withdraw.');
            }

            return;
        }
        if (!$somebodyOnIt) {
            throw new DispatchRefused('Nobody is on this incident yet. Assign a responder first.');
        }

        $fromStep = array_search($from, self::STAGES, true);
        $toStep = array_search($to, self::STAGES, true);
        if ($fromStep !== false && $toStep !== false && $toStep < $fromStep - 1) {
            throw new DispatchRefused('You can only go back one stage at a time.');
        }
    }

    /** Brings the furthest responder up to this point, and anyone who is past it back to it. */
    private function moveEveryone(Incident $incident, string $progress): void
    {
        $target = (new Assignment(['status' => $progress]))->step();
        $past = $incident->activeAssignments()->get()->filter(fn (Assignment $assignment) => $assignment->step() > $target);

        if ($past->isEmpty()) {
            $incident->furthestAssignment()->update(['status' => $progress]);
        }
        foreach ($past as $assignment) {
            $assignment->update(['status' => $progress]);
        }
    }

    /** Somebody's part has just ended. The rest go on, or the incident goes back to waiting. */
    private function carryOnWithout(Incident $incident, User $responder): void
    {
        Cache::forget(self::locationKey($incident->id, $responder->id));

        if (!$furthest = $incident->furthestAssignment()) {
            $incident->status = Incident::STATUS_REPORTED;
            $this->backToWaiting($incident);

            return;
        }

        $incident->status = $furthest->stage();
        if ($incident->assigned_responder_id === $responder->id) {
            $incident->assigned_responder_id = $incident->activeAssignments()->oldest('assigned_at')->value('responder_id');
        }
    }

    /** Where a responder's position during an incident is kept, for the patient's map. */
    public static function locationKey(int $incidentId, int $responderId): string
    {
        return "responder_location:{$incidentId}:{$responderId}";
    }

    /** Frees everyone who is still on an incident that has just closed. */
    private function endAssignments(Incident $incident): void
    {
        $resolved = $incident->status === Incident::STATUS_RESOLVED;

        $incident->activeAssignments()->update([
            'status' => $resolved ? Assignment::STATUS_COMPLETED : Assignment::STATUS_CANCELLED,
            'completed_at' => $resolved ? now() : null,
        ]);
    }

    private function backToWaiting(Incident $incident): void
    {
        $incident->assigned_responder_id = null;
        $incident->assigned_at = null;
        $this->clearSupport($incident);
    }

    private function clearSupport(Incident $incident): void
    {
        $incident->support_requested_at = null;
        $incident->support_note = null;
        $incident->dispatch_alerted_at = null;
    }

    /** The incident's conversation if this responder is part of it. Otherwise they start their own. */
    private function chatWith(Incident $incident, User $responder): ?int
    {
        return Conversation::query()
            ->whereKey($incident->conversation_id)
            ->where(fn ($query) => $query
                ->where('user_id1', $responder->id)
                ->orWhere('user_id2', $responder->id))
            ->value('id');
    }

    private function archiveChat(Incident $incident, bool $archive): void
    {
        $sharedWithAnother = Incident::query()
            ->open()
            ->where('conversation_id', $incident->conversation_id)
            ->whereKeyNot($incident->id)
            ->exists();

        if (!$incident->conversation_id || ($archive && $sharedWithAnother)) {
            return;
        }

        Conversation::whereKey($incident->conversation_id)->update([
            'is_archived' => $archive ? 'true' : 'false',
            'archived_at' => $archive ? now() : null,
        ]);
    }

    /**
     * Shown with the stage of the person it is about, or the incident's when they are not on it.
     *
     * @param string|null $status what this person did, when that is something else
     */
    private function log(Incident $incident, User $by, ?string $notes, ?string $status = null): void
    {
        $incident->statusUpdates()->create([
            'user_id' => $by->id,
            'status' => $status
                ?? $incident->activeAssignments()->where('responder_id', $by->id)->first()?->stage()
                ?? $incident->status,
            'notes' => $notes,
        ]);
    }

    private function lock(Incident $incident): Incident
    {
        return Incident::query()->whereKey($incident->id)->lockForUpdate()->firstOrFail();
    }

    /**
     * Saves everything or nothing, then tells everyone watching.
     *
     * @param Closure(): array{0: Incident, 1: mixed, 2: bool} $change the incident, what to return, and whether anything changed
     */
    private function change(Closure $change): mixed
    {
        // Tried again if two changes block each other.
        [$incident, $result, $changed] = DB::transaction($change, 3);

        if ($changed) {
            try {
                broadcast(new IncidentUpdated($incident))->toOthers();
            } catch (\Throwable $e) {
                // Already saved. Live updates being down must not look like a failure.
                report($e);
            }
        }

        return $result;
    }
}
