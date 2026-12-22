<?php

namespace App\Http\Resources;

use App\Models\Incident;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class IncidentResource extends JsonResource
{
    public static $wrap = null;

    /** An incident with its assignments and timeline, as every change returns it. */
    public static function withDetails(Incident $incident): self
    {
        return new self($incident->load([
            'assignments.responder:id,name,email,role,phone',
            'statusUpdates.user:id,name,role',
            'latestStatusUpdate.user:id,name,role',
        ]));
    }

    /**
     * Transform the resource into an array.
     */
    public function toArray(Request $request): array
    {
        [$lat, $lng] = $this->resolveCoordinates();
        $intel = $this->resolveConversationIntel();
        $responders = $this->countResponders();

        return [
            'id' => $this->id,
            'type' => $this->type,
            'location' => $this->location,
            'description' => $this->description,
            'conversation_id' => $this->conversation_id,
            'status' => $this->status,
            'reported_at' => optional($this->created_at)?->toIso8601String(),
            'reported_at_human' => optional($this->created_at)?->diffForHumans(),
            'lat' => $lat,
            'lng' => $lng,
            'latitude' => $lat,
            'longitude' => $lng,
            'location_lat' => $lat,
            'location_lng' => $lng,
            // Goes down when someone finishes their part early, but the total must still add up.
            'responders_required' => max((int) ($this->responders_required ?? 1), $responders),
            'responders_assigned' => $responders,
            'is_fulfilled' => (bool) ($this->is_fulfilled ?? false),
            'needs_dispatcher' => $this->needsDispatcher(),
            'support' => $this->describeSupport(),
            // The patient says they are safe. The incident goes on until staff close it.
            'safe_report' => $this->describeSafeReport(),
            'patient' => $this->when(
                $request->user()?->role === 'admin' && $this->relationLoaded('user') && $this->user !== null,
                fn () => ['name' => $this->user->name, 'phone' => $this->user->phone]
            ),
            // Only admins are sent these.
            'pending_offers' => $this->whenLoaded(
                'pendingOffers',
                fn () => IncidentOfferResource::collection($this->pendingOffers)
            ),
            // How many people said no.
            'declined_by' => $this->whenHas('declined_by_count'),
            'intel_summary' => $intel['summary'] ?? null,
            'intel_updated_at' => $intel['updated_at'] ?? null,
            'intel_recent_statements' => $intel['recent_statements'] ?? [],
            'intel' => $intel,
            'latest_update' => $this->whenLoaded('latestStatusUpdate', function () {
                return new IncidentStatusUpdateResource($this->latestStatusUpdate);
            }),
            'assignments' => IncidentAssignmentResource::collection(
                $this->whenLoaded('assignments', function () {
                    return $this->assignments;
                })
            ),
            'history' => IncidentStatusUpdateResource::collection(
                $this->whenLoaded('statusUpdates', function () {
                    return $this->statusUpdates;
                })
            ),
        ];
    }

    /** The search for more responders on an incident somebody is already on. Null when there are enough. */
    private function describeSupport(): ?array
    {
        $needed = $this->status === Incident::STATUS_REPORTED ? 0 : $this->respondersWanted();

        return $needed === 0 ? null : [
            'needed' => $needed,
            'note' => $this->support_note,
            'requested_at' => $this->support_requested_at?->toIso8601String(),
        ];
    }

    /**
     * Resolve latitude/longitude pair from stored latlng string.
     */
    private function resolveCoordinates(): array
    {
        if (!$this->latlng) {
            return [null, null];
        }

        $parts = explode(',', $this->latlng);
        if (count($parts) !== 2) {
            return [null, null];
        }

        return [
            is_numeric($parts[0]) ? (float) $parts[0] : null,
            is_numeric($parts[1]) ? (float) $parts[1] : null,
        ];
    }

    private function resolveConversationIntel(): ?array
    {
        $metadata = $this->metadata;

        if (!is_array($metadata) || empty($metadata['conversation_insights'])) {
            return null;
        }

        $intel = $metadata['conversation_insights'];

        if (!is_array($intel)) {
            return null;
        }

        if (isset($intel['recent_statements']) && is_array($intel['recent_statements'])) {
            $intel['recent_statements'] = array_values($intel['recent_statements']);
        }

        return $intel;
    }
}
