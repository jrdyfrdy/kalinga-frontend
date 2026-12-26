<?php

namespace App\Http\Resources;

use App\Services\ResponderLocations;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

class IncidentOfferResource extends JsonResource
{
    public static $wrap = null;

    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'status' => $this->status,
            'expires_at' => $this->expires_at->toIso8601String(),
            // Phones' clocks differ, so screens count down from this instead.
            'seconds_left' => max(0, (int) ceil(now()->diffInSeconds($this->expires_at, false))),
            'chosen_by_admin' => $this->offered_by !== null,
            'responder' => $this->whenLoaded('responder', fn () => [
                'id' => $this->responder->id,
                'name' => $this->responder->name,
            ]),
            // A straight line. Empty when either place is unknown.
            'distance_km' => $this->whenLoaded('incident', function () {
                $at = app(ResponderLocations::class)->of($this->responder_id);

                return $at ? $this->incident->distanceTo($at['latitude'], $at['longitude']) : null;
            }),
            'incident' => $this->whenLoaded('incident', fn () => (new IncidentResource($this->incident))->resolve($request)),
        ];
    }
}
