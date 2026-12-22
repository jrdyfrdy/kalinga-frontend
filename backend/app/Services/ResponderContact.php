<?php

namespace App\Services;

use App\Events\IncidentUpdated;
use App\Models\Incident;
use App\Models\IncidentResponderAssignment as Assignment;
use App\Models\User;
use Illuminate\Auth\Access\AuthorizationException;

/**
 * Notices responders who go silent during an incident, and tells admins.
 *
 * Losing signal is normal, so nobody is taken off an incident for it.
 */
class ResponderContact
{
    private const MINUTES_OF_SILENCE = 5;

    /** Their app reached the server. Never throws: that must not fail what the app was doing. */
    public function heardFrom(User $responder): void
    {
        try {
            $wasSilent = $this->silent()->where('responder_id', $responder->id)->with('incident')->get();

            Assignment::query()->active()->where('responder_id', $responder->id)->update(['last_contact_at' => now()]);

            foreach ($wasSilent as $assignment) {
                if ($this->endAlert($assignment)) {
                    $this->tell($assignment->incident, "{$responder->name} is back in contact.");
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    /** An admin got hold of them some other way. If they stay silent, admins are alerted again. */
    public function reached(Assignment $assignment, User $by): Incident
    {
        if ($by->role !== 'admin') {
            throw new AuthorizationException('Only an admin can do this.');
        }

        if ($this->endAlert($assignment)) {
            $this->tell($assignment->incident, "Reached {$assignment->responder->name}.", $by);
        }

        return $assignment->incident;
    }

    /** Open apps trigger this with their check-ins. Never throws. */
    public function alertSilent(): void
    {
        try {
            $overdue = fn () => Assignment::query()
                ->active()
                ->whereNull('contact_alerted_at')
                ->whereRaw('coalesce(last_contact_at, assigned_at) <= ?', [now()->subMinutes(self::MINUTES_OF_SILENCE)]);

            $silent = $overdue()
                ->whereHas('incident', fn ($incident) => $incident->open()->recentlyActive())
                ->with(['incident', 'responder:id,name'])
                ->get();

            foreach ($silent as $assignment) {
                // Checked again while saving: two check-ins can notice it at once, or they may just be back.
                if ($overdue()->whereKey($assignment->id)->update(['contact_alerted_at' => now()]) === 1) {
                    $this->tell($assignment->incident, sprintf(
                        '%s has not been in contact for %d minutes. Admins have been alerted.',
                        $assignment->responder->name,
                        self::MINUTES_OF_SILENCE
                    ));
                }
            }
        } catch (\Throwable $e) {
            report($e);
        }
    }

    private function silent()
    {
        return Assignment::query()->active()->whereNotNull('contact_alerted_at');
    }

    /** False when the alert had already ended. */
    private function endAlert(Assignment $assignment): bool
    {
        return $this->silent()->whereKey($assignment->id)->update([
            'contact_alerted_at' => null,
            'last_contact_at' => now(),
        ]) === 1;
    }

    private function tell(Incident $incident, string $note, ?User $by = null): void
    {
        $incident->statusUpdates()->create([
            'user_id' => $by?->id,
            'status' => $incident->status,
            'notes' => $note,
        ]);

        try {
            broadcast(new IncidentUpdated($incident->refresh()));
        } catch (\Throwable $e) {
            // Already saved. Open apps also learn of it when they next refresh.
            report($e);
        }
    }
}
