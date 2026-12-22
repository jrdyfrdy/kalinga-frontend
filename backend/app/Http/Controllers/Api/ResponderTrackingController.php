<?php

namespace App\Http\Controllers\Api;

use App\Events\ResponderLocationUpdated;
use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Models\IncidentResponderAssignment;
use App\Services\DispatchService;
use App\Services\ResponderContact;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

class ResponderTrackingController extends Controller
{
    /**
     * Update responder location during active incident response.
     * Broadcasts location to patient and caches for retrieval.
     */
    public function updateLocation(Request $request, Incident $incident, ResponderContact $contact)
    {
        $validated = $request->validate([
            'latitude' => ['required', 'numeric', 'between:-90,90'],
            'longitude' => ['required', 'numeric', 'between:-180,180'],
            'heading' => ['nullable', 'numeric', 'between:0,360'],
            'speed' => ['nullable', 'numeric', 'min:0'],
            'accuracy' => ['nullable', 'numeric', 'min:0'],
            'eta_minutes' => ['nullable', 'numeric', 'min:0'],
            'distance_remaining_km' => ['nullable', 'numeric', 'min:0'],
        ]);

        $user = $request->user();

        // Verify the user is assigned to this incident
        $assignment = $incident->assignments()
            ->where('responder_id', $user->id)
            ->whereNotIn('status', [
                IncidentResponderAssignment::STATUS_COMPLETED,
                IncidentResponderAssignment::STATUS_CANCELLED,
            ])
            ->first();

        if (!$assignment && !in_array($user->role, ['admin'])) {
            return response()->json([
                'message' => 'You are not assigned to this incident.',
            ], 403);
        }

        // Cache location data for retrieval (5 minute TTL with sliding expiration)
        $locationData = [
            'responder_id' => $user->id,
            'responder_name' => $user->name,
            'latitude' => $validated['latitude'],
            'longitude' => $validated['longitude'],
            'heading' => $validated['heading'] ?? null,
            'speed' => $validated['speed'] ?? null,
            'accuracy' => $validated['accuracy'] ?? null,
            'eta_minutes' => $validated['eta_minutes'] ?? null,
            'distance_remaining_km' => $validated['distance_remaining_km'] ?? null,
            'status' => $incident->status,
            'updated_at' => now()->toIso8601String(),
        ];

        Cache::put(DispatchService::locationKey($incident->id, $user->id), $locationData, now()->addMinutes(5));
        $contact->heardFrom($user);

        // Broadcast the location update
        broadcast(new ResponderLocationUpdated(
            $incident->id,
            $user->id,
            $user->name,
            $validated['latitude'],
            $validated['longitude'],
            $validated['heading'] ?? null,
            $validated['speed'] ?? null,
            $validated['accuracy'] ?? null,
            $validated['eta_minutes'] ?? null,
            $validated['distance_remaining_km'] ?? null,
            $incident->status
        ))->toOthers();

        return response()->json([
            'message' => 'Location updated successfully.',
            'data' => $locationData,
        ]);
    }

    /**
     * Get the current responder location for an incident (for patient).
     * This endpoint allows patients to poll for location if WebSocket fails.
     */
    public function getResponderLocation(Request $request, Incident $incident)
    {
        $user = $request->user();

        // Verify patient is the reporter or incident owner
        $isOwner = $incident->user_id === $user->id;
        $isAdmin = in_array($user->role, ['admin']);

        if (!$isOwner && !$isAdmin) {
            return response()->json([
                'message' => 'You do not have access to this incident tracking.',
            ], 403);
        }

        // The responder who is furthest, and that person's own position.
        $activeAssignment = $incident->furthestAssignment();
        $locationData = $this->locationOf($activeAssignment);

        if (!$locationData) {
            return response()->json([
                'message' => 'No active responder location available.',
                'data' => null,
            ], 404);
        }

        return response()->json([
            'data' => [
                'location' => $locationData,
                'incident' => [
                    'id' => $incident->id,
                    'type' => $incident->type,
                    'status' => $incident->status,
                    'location' => $incident->location,
                    'latlng' => $incident->latlng,
                ],
                'responder' => $activeAssignment ? [
                    'id' => $activeAssignment->responder->id,
                    'name' => $activeAssignment->responder->name,
                    'phone' => $activeAssignment->responder->phone,
                    'profile_image' => $activeAssignment->responder->profile_image,
                ] : null,
            ],
        ]);
    }

    /**
     * Get active tracking status for patient's incidents
     */
    public function getMyActiveRescue(Request $request)
    {
        $user = $request->user();

        $activeIncident = Incident::where('user_id', $user->id)
            ->open()
            // An old report that nobody answered must not look like it is still waiting.
            ->where(fn ($query) => $query
                ->where('status', '!=', Incident::STATUS_REPORTED)
                ->orWhere(fn ($reported) => $reported->recentlyActive()))
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->first();

        if (!$activeIncident || $activeIncident->status === Incident::STATUS_REPORTED) {
            return response()->json([
                'has_active_rescue' => false,
                'waiting_sos' => $activeIncident ? [
                    'incident_id' => $activeIncident->id,
                    'safe_report' => $activeIncident->describeSafeReport(),
                    'created_at' => $activeIncident->created_at?->toIso8601String(),
                ] : null,
                'data' => null,
            ]);
        }

        // The patient follows whoever is furthest, at that person's own position.
        $activeAssignment = $activeIncident->furthestAssignment();
        $locationData = $this->locationOf($activeAssignment);

        // Parse incident coordinates
        $incidentCoords = null;
        if ($activeIncident->latlng) {
            $parts = explode(',', $activeIncident->latlng);
            if (count($parts) === 2) {
                $incidentCoords = [
                    'latitude' => (float) trim($parts[0]),
                    'longitude' => (float) trim($parts[1]),
                ];
            }
        }

        return response()->json([
            'has_active_rescue' => true,
            'waiting_sos' => null,
            'data' => [
                'incident' => [
                    'id' => $activeIncident->id,
                    'type' => $activeIncident->type,
                    'status' => $activeIncident->status,
                    'location' => $activeIncident->location,
                    'coordinates' => $incidentCoords,
                    'safe_report' => $activeIncident->describeSafeReport(),
                    'created_at' => $activeIncident->created_at?->toIso8601String(),
                ],
                'responder' => $activeAssignment ? [
                    'id' => $activeAssignment->responder->id,
                    'name' => $activeAssignment->responder->name,
                    'phone' => $activeAssignment->responder->phone,
                    'profile_image' => $activeAssignment->responder->profile_image,
                ] : null,
                // How many more responders are on it.
                'others' => max(0, $activeIncident->activeAssignments()->count() - 1),
                'responder_location' => $locationData,
            ],
        ]);
    }

    private function locationOf(?IncidentResponderAssignment $assignment): ?array
    {
        return $assignment
            ? Cache::get(DispatchService::locationKey($assignment->incident_id, $assignment->responder_id))
            : null;
    }
}
