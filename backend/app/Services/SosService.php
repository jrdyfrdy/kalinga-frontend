<?php

namespace App\Services;

use App\Events\IncidentUpdated;
use App\Exceptions\DispatchRefused;
use App\Models\Conversation;
use App\Models\Incident;
use App\Models\User;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Records a patient's SOS as an incident, whether or not anyone can respond yet.
 *
 * A repeat SOS updates the patient's open incident instead of starting another one.
 * Bad or missing details are dropped, never refused: an SOS must always be recorded.
 */
class SosService
{
    public function __construct(private OfferService $offers)
    {
    }

    /**
     * @param array<string, mixed> $details Untrusted input from the patient's device.
     * @param User|null $contact Who the patient is messaging. Asked first if they are an available
     *                           responder and nobody else has been asked yet.
     */
    public function record(
        User $patient,
        array $details,
        ?User $contact = null,
        ?Conversation $conversation = null
    ): SosReceipt {
        [$incident, $changed] = DB::transaction(fn () => $this->createOrUpdate($patient, $details, $conversation));

        // From here on the SOS is saved. Nothing below may make the request fail.
        if ($changed) {
            $this->tellStaff($incident);
        }
        if ($contact) {
            $this->offers->offerToContact($incident, $contact);
        }
        $this->offers->sweep();

        return new SosReceipt($incident->refresh());
    }

    /**
     * The patient says they are safe, or that it was a false alarm. Responders are told and decide:
     * the patient may be wrong or under pressure, so this stops nothing.
     *
     * @param string $kind Incident::SAFE or Incident::FALSE_ALARM
     */
    public function reportSafe(Incident $incident, User $patient, string $kind, ?string $note): Incident
    {
        $note = $this->text($note, 400);

        return $this->change($incident, $patient, function (Incident $incident) use ($kind, $note) {
            if ($incident->safe_report === $kind && $incident->safe_report_note === $note) {
                return null;
            }

            $incident->safe_report = $kind;
            $incident->safe_report_note = $note;
            $incident->safe_reported_at = now();
            $says = $kind === Incident::SAFE ? 'Patient says they are safe' : 'Patient says it was a false alarm';

            return $says.($note === null ? '.' : ": {$note}");
        });
    }

    /** Takes back a safe report. */
    public function stillNeedsHelp(Incident $incident, User $patient): Incident
    {
        $incident = $this->change($incident, $patient, function (Incident $incident) {
            if ($incident->safe_report === null) {
                return null;
            }
            $incident->clearSafeReport();

            return 'Patient still needs help.';
        });
        $this->offers->sweep();

        return $incident;
    }

    /**
     * Changes a patient's own open incident and tells staff.
     *
     * @param Closure(Incident): ?string $change returns what to write on the timeline, or null when nothing changed
     */
    private function change(Incident $incident, User $patient, Closure $change): Incident
    {
        [$incident, $changed] = DB::transaction(function () use ($incident, $patient, $change) {
            $incident = Incident::whereKey($incident->id)->lockForUpdate()->firstOrFail();
            if ($incident->user_id !== $patient->id) {
                throw new AuthorizationException('This is not your SOS.');
            }
            if (!$incident->isOpen()) {
                throw new DispatchRefused('This SOS has already been closed. If you need help, send a new one.');
            }

            $note = $change($incident);
            if ($note !== null) {
                $incident->save();
                $this->log($incident, $patient, $note);
            }

            return [$incident, $note !== null];
        });

        if ($changed) {
            $this->tellStaff($incident);
        }

        return $incident;
    }

    private function tellStaff(Incident $incident): void
    {
        try {
            broadcast(new IncidentUpdated($incident))->toOthers();
        } catch (\Throwable $e) {
            // Already saved. Open apps also learn of it when they next refresh.
            report($e);
        }
    }

    /** @return array{0: Incident, 1: bool} the incident, and whether staff need to hear about it */
    private function createOrUpdate(User $patient, array $details, ?Conversation $conversation): array
    {
        // Two presses at the same moment must not create two incidents.
        User::whereKey($patient->id)->lockForUpdate()->first();

        $incident = Incident::query()
            ->where('user_id', $patient->id)
            ->open()
            ->recentlyActive()
            ->latest('created_at')
            ->latest('id')
            ->lockForUpdate()
            ->first();

        $position = $this->position($details);
        $triggeredAt = $this->text($details['triggered_at'] ?? null, 100);
        // The app sends this once the phone has given up looking.
        $locationFailed = $this->text($details['location_error'] ?? null, 500) !== null;

        if (!$incident) {
            $incident = Incident::create([
                ...$this->describe($details, $position),
                'user_id' => $patient->id,
                'conversation_id' => $conversation?->id,
                'status' => Incident::STATUS_REPORTED,
                'responders_required' => $this->respondersRequired($details),
                'metadata' => [
                    'sos_triggered_at' => $triggeredAt,
                    'awaiting_location' => $position === null && !$locationFailed,
                ],
            ]);
            $this->log($incident, $patient, 'Emergency SOS received.');

            return [$incident, true];
        }

        $incident->conversation_id ??= $conversation?->id;

        // The button, the location that follows it and the chat message all belong to one press.
        $samePress = $triggeredAt !== null && ($incident->metadata['sos_triggered_at'] ?? null) === $triggeredAt;
        $moved = $position !== null && $position !== $incident->latlng;

        if ($moved) {
            $incident->fill($this->describe($details, $position));
        }

        $incident->metadata = [
            ...($incident->metadata ?? []),
            'sos_triggered_at' => $triggeredAt,
            'awaiting_location' => ($incident->metadata['awaiting_location'] ?? false) && $position === null && !$locationFailed,
        ];
        $incident->updated_at = now();
        if (!$samePress) {
            $incident->clearSafeReport();
        }
        $incident->save();

        if ($samePress && !$moved) {
            return [$incident, false];
        }

        $note = $samePress ? 'Patient\'s location received.' : 'Patient sent the SOS again.';
        $extra = $this->text($details['notes'] ?? null, 1000);
        $this->log($incident, $patient, $extra ? "{$note} Notes: {$extra}" : $note);

        return [$incident, true];
    }

    private function log(Incident $incident, User $user, string $note): void
    {
        $incident->statusUpdates()->create([
            'user_id' => $user->id,
            'status' => $incident->status,
            'notes' => $note,
        ]);
    }

    /**
     * Without a position, latlng stays empty: a stand-in would send responders to the wrong place.
     *
     * @return array{type: string, location: string, latlng: string|null, description: string}
     */
    private function describe(array $details, ?string $position): array
    {
        $type = $this->text($details['incident_type'] ?? null, 100) ?? 'Emergency SOS';
        $label = $this->text($details['location_label'] ?? null, 250);
        $notes = $this->text($details['notes'] ?? null, 1000);

        if ($position !== null) {
            $label ??= 'Coordinates: ' . str_replace(',', ', ', $position);
        }

        return [
            'type' => $type,
            'location' => $label ?? 'Location unknown',
            'latlng' => $position,
            'description' => $this->formatIncidentDescription([
                'incident_type' => $type,
                'location_label' => $label,
                'latlng' => $position,
                'raw_description' => $this->text($details['description'] ?? null, 5000) ?? 'Emergency SOS triggered.',
                'triggered_at' => $this->text($details['triggered_at'] ?? null, 100),
                'reported_at' => now(),
                'accuracy' => $details['accuracy'] ?? null,
                'map_url' => $position ? "https://www.google.com/maps?q={$position}" : null,
                'notes' => $notes,
                'location_error' => $this->text($details['location_error'] ?? null, 500),
            ]),
        ];
    }

    /** "latitude,longitude", or null when the device did not send a usable position. */
    private function position(array $details): ?string
    {
        $latitude = $details['latitude'] ?? null;
        $longitude = $details['longitude'] ?? null;

        if (!is_numeric($latitude) || !is_numeric($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            return null;
        }

        return sprintf('%.6F,%.6F', $latitude, $longitude);
    }

    private function respondersRequired(array $details): int
    {
        $requested = $details['responders_required'] ?? 1;

        return is_numeric($requested) ? (int) max(1, min(10, $requested)) : 1;
    }

    private function text(mixed $value, int $limit): ?string
    {
        if (!is_string($value) && !is_numeric($value)) {
            return null;
        }

        // Postgres refuses null bytes and broken UTF-8.
        $clean = trim(str_replace("\0", '', mb_scrub((string) $value)));

        return $clean === '' ? null : Str::limit($clean, $limit);
    }

    private function formatIncidentDescription(array $metadata): string
    {
        $incidentType = trim((string) ($metadata['incident_type'] ?? ''));
        if ($incidentType === '') {
            $incidentType = 'Emergency Alert';
        }

        $headline = '🚨 ' . $incidentType;
        if (!Str::contains(Str::lower($incidentType), 'report')) {
            $headline .= ' reported';
        }

        $locationLabel = trim((string) ($metadata['location_label'] ?? ''));
        if ($locationLabel === '') {
            $locationLine = 'Address: Unknown location';
        } else {
            $addressPrefix = Str::contains(Str::lower($locationLabel), ['street', 'road', 'ave', 'barangay', 'city', 'province'])
                ? 'Address: '
                : 'Location: ';
            $locationLine = $addressPrefix . $locationLabel;
        }

        $latlng = trim((string) ($metadata['latlng'] ?? ''));
        $coordinateLine = $latlng !== '' ? 'Coordinates: ' . $latlng : null;

        $timestampLine = null;
        $timestampCandidate = $metadata['triggered_at'] ?? null;

        if ($timestampCandidate instanceof Carbon) {
            $timestamp = $timestampCandidate->copy();
        } elseif (is_string($timestampCandidate) && $timestampCandidate !== '') {
            try {
                $timestamp = Carbon::parse($timestampCandidate);
            } catch (\Throwable $exception) {
                $timestamp = null;
            }
        } else {
            $timestamp = null;
        }

        if (!$timestamp) {
            $reportedAt = $metadata['reported_at'] ?? null;
            if ($reportedAt instanceof Carbon) {
                $timestamp = $reportedAt->copy();
            } elseif ($reportedAt) {
                try {
                    $timestamp = Carbon::parse((string) $reportedAt);
                } catch (\Throwable $exception) {
                    $timestamp = null;
                }
            }
        }

        if ($timestamp) {
            $timezone = config('app.timezone') ?: 'UTC';
            $timestampLine = 'Reported: ' . $timestamp->setTimezone($timezone)->format('M j, Y g:i A T');
        }

        $accuracyValue = $metadata['accuracy'] ?? null;
        $accuracyLine = is_numeric($accuracyValue)
            ? 'Accuracy: ±' . (int) round($accuracyValue) . 'm'
            : null;

        $mapUrl = trim((string) ($metadata['map_url'] ?? ''));
        $mapLine = $mapUrl !== '' ? 'Map: ' . $mapUrl : null;

        $rawDescription = trim((string) ($metadata['raw_description'] ?? ''));
        $notes = trim((string) ($metadata['notes'] ?? ''));
        $locationError = trim((string) ($metadata['location_error'] ?? ''));

        $detailSegments = $this->extractIncidentDetails($rawDescription);

        if ($notes !== '') {
            $detailSegments[] = 'Notes: ' . $notes;
        }

        if ($locationError !== '') {
            $detailSegments[] = 'Location error: ' . $locationError;
        }

        $detailSegments = array_values(array_unique(array_filter($detailSegments)));

        $lines = array_values(array_filter([
            $headline,
            $locationLine,
            $coordinateLine,
            $timestampLine,
            $accuracyLine,
            $mapLine,
        ]));

        if (count($detailSegments) === 1) {
            $lines[] = 'Details: ' . $detailSegments[0];
        } elseif (count($detailSegments) > 1) {
            $lines[] = 'Details:';
            foreach ($detailSegments as $detail) {
                $lines[] = '- ' . $detail;
            }
        }

        return implode("\n", $lines);
    }

    private function extractIncidentDetails(?string $rawDescription): array
    {
        if (!$rawDescription) {
            return [];
        }

        $lines = preg_split('/\r\n|\r|\n/', $rawDescription) ?: [];
        $details = [];

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '') {
                continue;
            }

            $lower = Str::lower($trimmed);

            if (Str::startsWith($trimmed, '🚨')) {
                continue;
            }

            if (Str::startsWith($lower, [
                'time:',
                'coordinates:',
                'accuracy:',
                'map:',
                'notes:',
                'location:',
                'address:',
                'reported:',
                'details:',
            ])) {
                continue;
            }

            $details[] = $trimmed;
        }

        if (empty($details) && count($lines) === 1) {
            return [trim($lines[0])];
        }

        return $details;
    }
}
