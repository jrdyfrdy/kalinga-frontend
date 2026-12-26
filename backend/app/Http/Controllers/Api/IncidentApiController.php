<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\IncidentAssignmentResource;
use App\Http\Resources\IncidentOfferResource;
use App\Http\Resources\IncidentResource;
use App\Http\Resources\IncidentStatusUpdateResource;
use App\Models\Conversation;
use App\Models\Hospital;
use App\Models\Incident;
use App\Models\IncidentOffer;
use App\Models\IncidentResponderAssignment;
use App\Models\Message;
use App\Models\User;
use App\Services\DispatchService;
use App\Services\HospitalCapabilityService;
use App\Services\OfferService;
use App\Services\ResponderContact;
use App\Services\SmartRoutingService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;
use Illuminate\Support\Collection;

class IncidentApiController extends Controller
{
    public function __construct(
        private HospitalCapabilityService $hospitalCapabilityService,
        private SmartRoutingService $smartRoutingService,
        private DispatchService $dispatchService,
        private OfferService $offers
    ) {
    }

    public function index(Request $request)
    {
        $statuses = $this->normalizeStatuses($request->query('status'));

        $query = Incident::query()
            ->visibleTo($request->user())
            ->with([
                'assignments.responder:id,name,email,role,phone',
                'statusUpdates' => function ($builder) {
                    $builder->with('user:id,name,role')->latest()->limit(25);
                },
                'latestStatusUpdate.user:id,name,role',
            ])
            ->orderByDesc('created_at');

        if ($request->user()->role === 'admin') {
            $query->with(['pendingOffers.responder:id,name', 'user:id,name,phone'])->withCount([
                // An admin can ask the same person twice, so people are counted, not answers.
                'offers as declined_by_count' => fn ($offers) => $offers
                    ->where('status', IncidentOffer::DECLINED)
                    ->select(DB::raw('count(distinct responder_id)')),
            ]);
        }

        if (!empty($statuses)) {
            $query->whereIn('status', $statuses);
        } elseif (!$request->boolean('include_cancelled', false)) {
            $query->where('status', '!=', Incident::STATUS_CANCELLED);
        }

        if (!$request->boolean('include_resolved', true)) {
            $query->where('status', '!=', Incident::STATUS_RESOLVED);
        }

        $perPage = (int) $request->query('per_page', 0);

        if ($perPage > 0) {
            $paginated = $query->paginate($perPage);
            return IncidentResource::collection($paginated)
                ->additional([
                    'meta' => [
                        'pagination' => [
                            'total' => $paginated->total(),
                            'per_page' => $paginated->perPage(),
                            'current_page' => $paginated->currentPage(),
                            'last_page' => $paginated->lastPage(),
                        ],
                    ],
                ]);
        }

        $incidents = $query->get();

        return IncidentResource::collection($incidents);
    }

    public function show(Request $request, Incident $incident)
    {
        abort_unless($incident->isVisibleTo($request->user()), 403, 'You do not have access to this incident.');

        $incident->load([
            'assignments.responder:id,name,email,role,phone',
            'statusUpdates' => function ($builder) {
                $builder->with('user:id,name,role')->latest()->limit(50);
            },
            'latestStatusUpdate.user:id,name,role',
            'user:id,name,role,profile_image,phone',
        ]);

        if ($request->user()->role === 'admin') {
            $incident->load('pendingOffers.responder:id,name');
        }

        return new IncidentResource($incident);
    }

    public function conversation(Request $request, Incident $incident)
    {
        $responder = $request->user();

        if (!$responder instanceof User) {
            abort(403, 'Unauthorized');
        }

        if (!$this->userCanAccessIncident($responder, $incident)) {
            abort(403, 'You are not assigned to this incident.');
        }

        $incident->loadMissing(['user:id,name,role,profile_image,phone']);
        $patient = $incident->user;

        if (!$patient) {
            return response()->json([
                'conversation' => null,
                'message' => 'Incident is not linked to a reporting user yet.',
            ], 404);
        }

        $conversation = $incident->conversation_id
            ? Conversation::find($incident->conversation_id)
            : $this->firstOrCreateConversation($patient->id, $responder->id);

        if (!$incident->conversation_id && $conversation) {
            $incident->conversation_id = $conversation->id;
            $incident->save();
        }

        $messages = $this->fetchConversationMessages(
            $patient->id,
            $responder->id,
            $conversation?->id,
            $incident->id
        );

        $payload = $this->formatConversationPayload(
            $conversation,
            $patient,
            $responder,
            $incident,
            $messages
        );

        return response()->json([
            'conversation' => $payload,
        ]);
    }

    public function hospitalRecommendations(Request $request, Incident $incident)
    {
        [$incidentLat, $incidentLng] = $this->extractCoordinates($incident->latlng);

        if ($incidentLat === null || $incidentLng === null) {
            $metadata = is_array($incident->metadata) ? $incident->metadata : [];
            $metadataLat = $this->resolveCoordinateFromMetadata($metadata['lat'] ?? $metadata['latitude'] ?? null);
            $metadataLng = $this->resolveCoordinateFromMetadata($metadata['lng'] ?? $metadata['lon'] ?? $metadata['longitude'] ?? null);

            if ($metadataLat !== null && $metadataLng !== null) {
                $incidentLat = $metadataLat;
                $incidentLng = $metadataLng;
            }
        }

        $hospitals = Hospital::query()
            ->with(['resources' => function ($query) {
                $query->select('id', 'hospital_id', 'name', 'category', 'quantity', 'is_critical');
            }])
            ->whereNotNull('latitude')
            ->whereNotNull('longitude')
            ->get();

        if ($hospitals->isEmpty()) {
            return response()->json([
                'data' => [],
                'meta' => [
                    'incident_has_coordinates' => $incidentLat !== null && $incidentLng !== null,
                    'reason' => 'no_hospitals_configured',
                ],
            ]);
        }

        $limit = max(1, (int) $request->query('limit', 5));

        $recommendations = $hospitals
            ->map(function (Hospital $hospital) use ($incidentLat, $incidentLng) {
                $lat = $hospital->latitude !== null ? (float) $hospital->latitude : null;
                $lng = $hospital->longitude !== null ? (float) $hospital->longitude : null;

                $distance = null;
                if ($incidentLat !== null && $incidentLng !== null && $lat !== null && $lng !== null) {
                    $distance = $this->calculateDistance($incidentLat, $incidentLng, $lat, $lng);
                }

                $resourceProfile = $this->hospitalCapabilityService->buildResourceProfile($hospital);
                $distanceScore = $this->hospitalCapabilityService->distanceScore($distance);
                $priorityScore = $this->hospitalCapabilityService->priorityScore($resourceProfile['score'], $distanceScore);
                $capabilities = $this->inferHospitalCapabilities($hospital);

                return [
                    'id' => $hospital->id,
                    'name' => $hospital->name,
                    'address' => $hospital->address,
                    'contact_number' => $hospital->contact_number ?? $hospital->contact,
                    'type' => $hospital->type,
                    'capabilities' => $capabilities,
                    'latitude' => $lat,
                    'longitude' => $lng,
                    'distance_km' => $distance,
                    'capacity' => $hospital->capacity,
                    'emergency_services' => (bool) $hospital->emergency_services,
                    'capability_score' => $resourceProfile['score'],
                    'distance_score' => $distanceScore,
                    'priority_score' => $priorityScore,
                    'resource_profile' => $resourceProfile,
                ];
            })
            ->sortByDesc(function (array $payload) {
                return $payload['priority_score'];
            })
            ->values()
            ->take($limit)
            ->values();

        return response()->json([
            'data' => $recommendations,
            'meta' => [
                'incident_has_coordinates' => $incidentLat !== null && $incidentLng !== null,
            ],
        ]);
    }

    /**
     * Get AI-powered smart responder recommendations for an incident.
     * Uses multiple factors: proximity, workload, experience, and response time history.
     */
    public function smartResponderRecommendations(Request $request, Incident $incident)
    {
        [$incidentLat, $incidentLng] = $this->extractCoordinates($incident->latlng);

        // Fallback to metadata if latlng is not set
        if ($incidentLat === null || $incidentLng === null) {
            $metadata = is_array($incident->metadata) ? $incident->metadata : [];
            $incidentLat = $this->resolveCoordinateFromMetadata($metadata['lat'] ?? $metadata['latitude'] ?? null);
            $incidentLng = $this->resolveCoordinateFromMetadata($metadata['lng'] ?? $metadata['lon'] ?? $metadata['longitude'] ?? null);
        }

        $limit = max(1, (int) $request->query('limit', 5));

        $recommendations = $this->smartRoutingService->getSmartRecommendations(
            $incident,
            $incidentLat,
            $incidentLng,
            $limit
        );

        return response()->json($recommendations);
    }

    /** Everyone an admin could send or phone about an incident, most useful first. */
    public function responders(Incident $incident)
    {
        $patient = $incident->user;

        return response()->json([
            'responders' => $this->offers->choices($incident),
            'patient' => $patient ? ['name' => $patient->name, 'phone' => $patient->phone] : null,
        ]);
    }

    public function assign(Request $request, Incident $incident)
    {
        $validated = $request->validate([
            'responder_id' => ['nullable', 'integer', 'exists:users,id'],
            'notes' => ['nullable', 'string', 'max:500'],
        ]);

        // Someone else has to accept first, so the answer carries an offer instead of an assignment.
        if (isset($validated['responder_id']) && (int) $validated['responder_id'] !== $request->user()->id) {
            $offer = $this->offers->offer($incident, User::findOrFail($validated['responder_id']), $request->user());

            return IncidentResource::withDetails($incident)->additional(['offer' => new IncidentOfferResource($offer)]);
        }

        $assignment = $this->dispatchService->assign($incident, $request->user(), $validated['notes'] ?? null);
        $this->offers->sweep();

        return IncidentResource::withDetails($assignment->incident)
            ->additional([
                'assignment' => new IncidentAssignmentResource($assignment),
            ]);
    }

    public function updateStatus(Request $request, Incident $incident)
    {
        $validated = $request->validate([
            'status' => ['required', Rule::in(Incident::allowedStatuses())],
            'notes' => ['nullable', 'string', 'max:500'],
            'relies_on_safe_report' => ['sometimes', 'boolean'],
        ]);

        $incident = $this->dispatchService->changeStatus(
            $incident,
            $request->user(),
            $validated['status'],
            $validated['notes'] ?? null,
            (bool) ($validated['relies_on_safe_report'] ?? false)
        );
        $this->offers->sweep();

        return IncidentResource::withDetails($incident);
    }

    public function withdraw(Request $request, Incident $incident)
    {
        $validated = $request->validate([
            'reason' => ['required', 'string', 'max:450'],
        ]);

        $incident = $this->dispatchService->withdraw($incident, $request->user(), $validated['reason']);
        $this->offers->sweep();

        return IncidentResource::withDetails($incident);
    }

    public function finish(Request $request, Incident $incident)
    {
        $incident = $this->dispatchService->finish($incident, $request->user());
        $this->offers->sweep();

        return IncidentResource::withDetails($incident);
    }

    public function requestSupport(Request $request, Incident $incident)
    {
        $validated = $request->validate([
            'responders' => ['required', 'integer', 'min:1', 'max:10'],
            'note' => ['nullable', 'string', 'max:400'],
        ]);

        $incident = $this->dispatchService->requestSupport(
            $incident,
            $request->user(),
            (int) $validated['responders'],
            $validated['note'] ?? null
        );
        $this->offers->sweep();

        // Read again, because the search may have found that nobody is free.
        return IncidentResource::withDetails($incident->refresh());
    }

    public function cancelSupport(Request $request, Incident $incident)
    {
        $incident = $this->dispatchService->cancelSupport($incident, $request->user());
        $this->offers->sweep();

        return IncidentResource::withDetails($incident);
    }

    /** An admin got hold of a responder who had gone silent. */
    public function contacted(
        Request $request,
        Incident $incident,
        IncidentResponderAssignment $assignment,
        ResponderContact $contact
    ) {
        abort_unless($assignment->incident_id === $incident->id, 404);

        return IncidentResource::withDetails($contact->reached($assignment, $request->user()));
    }

    public function history(Request $request, Incident $incident)
    {
        abort_unless($incident->isVisibleTo($request->user()), 403, 'You do not have access to this incident.');

        $incident->load(['statusUpdates.user:id,name,role']);

        return IncidentStatusUpdateResource::collection($incident->statusUpdates);
    }

    private function calculateDistance(float $lat1, float $lng1, float $lat2, float $lng2): float
    {
        $earthRadius = 6371; // Earth's radius in kilometers

        $dLat = deg2rad($lat2 - $lat1);
        $dLng = deg2rad($lng2 - $lng1);

        $a = sin($dLat / 2) * sin($dLat / 2)
            + cos(deg2rad($lat1)) * cos(deg2rad($lat2))
            * sin($dLng / 2) * sin($dLng / 2);

        $c = 2 * atan2(sqrt($a), sqrt(1 - $a));

        return $earthRadius * $c;
    }

    private function extractCoordinates(?string $latlng): array
    {
        if (!$latlng) {
            return [null, null];
        }

        $parts = explode(',', $latlng);
        if (count($parts) !== 2) {
            return [null, null];
        }

        $lat = is_numeric($parts[0]) ? (float) $parts[0] : null;
        $lng = is_numeric($parts[1]) ? (float) $parts[1] : null;

        return [$lat, $lng];
    }

    private function resolveCoordinateFromMetadata($value): ?float
    {
        if ($value === null) {
            return null;
        }

        if (is_numeric($value)) {
            return (float) $value;
        }

        if (is_string($value)) {
            $trimmed = trim($value);
            return is_numeric($trimmed) ? (float) $trimmed : null;
        }

        return null;
    }

    private function firstOrCreateConversation(int $userA, int $userB): ?Conversation
    {
        if ($userA === $userB) {
            return null;
        }

        $pair = [$userA, $userB];
        sort($pair);

        $conversation = Conversation::query()
            ->where('user_id1', $pair[0])
            ->where('user_id2', $pair[1])
            ->where('is_archived', 'false')
            ->first();

        if ($conversation) {
            return $conversation;
        }

        return Conversation::create([
            'user_id1' => $pair[0],
            'user_id2' => $pair[1],
            'is_archived' => 'false',
        ]);
    }

    /**
     * Fetch messages strictly scoped to an incident.
     *
     * IMPORTANT: This method enforces incident-scoped message isolation.
     * When an incident_id is provided, ONLY messages belonging to that incident
     * are returned. This prevents archived/closed incident messages from leaking
     * into new conversations between the same patient/responder pair.
     *
     * @return \Illuminate\Support\Collection<int, array<string, mixed>>
     */
    private function fetchConversationMessages(
        int $userA,
        int $userB,
        ?int $conversationId = null,
        ?int $incidentId = null,
        int $limit = 200
    ): Collection
    {
        $query = Message::query()
            ->with([
                'sender:id,name,role,profile_image',
                'receiver:id,name,role,profile_image',
            ])
            ->whereNull('group_id')
            ->orderByDesc('created_at');

        // STRICT INCIDENT SCOPING: Always prioritize incident_id filtering.
        // This ensures that each incident's conversation is completely isolated.
        if ($incidentId) {
            // Only return messages for this specific incident - no fallbacks
            $query->where('incident_id', $incidentId);
        } elseif ($conversationId) {
            // Filter by conversation but exclude messages from archived/resolved incidents
            $query->where('conversation_id', $conversationId)
                ->where(function ($q) {
                    $q->whereNull('incident_id')
                        ->orWhereHas('incident', function ($incidentQuery) {
                            $incidentQuery->whereNotIn('status', [
                                Incident::STATUS_RESOLVED,
                                Incident::STATUS_CANCELLED,
                            ]);
                        });
                });
        } else {
            // Legacy fallback: filter by user pair but exclude archived incident messages
            $query->where(function ($builder) use ($userA, $userB) {
                $builder->where(function ($inner) use ($userA, $userB) {
                    $inner->where('sender_id', $userA)->where('receiver_id', $userB);
                })->orWhere(function ($inner) use ($userA, $userB) {
                    $inner->where('sender_id', $userB)->where('receiver_id', $userA);
                });
            })
            ->where(function ($q) {
                $q->whereNull('incident_id')
                    ->orWhereHas('incident', function ($incidentQuery) {
                        $incidentQuery->whereNotIn('status', [
                            Incident::STATUS_RESOLVED,
                            Incident::STATUS_CANCELLED,
                        ]);
                    });
            });
        }

        return $query
            ->limit($limit)
            ->get()
            ->sortBy('created_at')
            ->values()
            ->map(function (Message $message) {
                $timestamp = optional($message->created_at)?->toIso8601String();

                return [
                    'id' => $message->id,
                    'text' => $message->message,
                    'body' => $message->message,
                    'senderId' => $message->sender_id,
                    'receiverId' => $message->receiver_id,
                    'sender' => $message->sender?->name,
                    'sender_name' => $message->sender?->name,
                    'senderRole' => $message->sender?->role,
                    'timestamp' => $timestamp,
                    'createdAt' => $timestamp,
                    'incidentId' => $message->incident_id,
                ];
            });
    }

    private function formatConversationPayload(
        ?Conversation $conversation,
        User $patient,
        User $responder,
        Incident $incident,
        Collection $messages
    ): array {
        $participantPayload = [
            'id' => $patient->id,
            'name' => $patient->name,
            'role' => $patient->role,
            'avatar' => $patient->profile_image,
            'profile_image' => $patient->profile_image,
            'phone' => $patient->phone,
        ];

        $responderPayload = [
            'id' => $responder->id,
            'name' => $responder->name,
            'role' => $responder->role,
            'avatar' => $responder->profile_image,
            'profile_image' => $responder->profile_image,
            'phone' => $responder->phone,
        ];

        $title = $incident->type ?? 'Incident #' . $incident->id;

        return [
            'id' => $conversation?->id ?? ('user-' . $participantPayload['id']),
            'conversationId' => $conversation?->id,
            'incidentId' => $incident->id,
            'title' => $title,
            'reference' => 'Incident #' . $incident->id,
            'participant' => $participantPayload,
            'participants' => [$participantPayload, $responderPayload],
            'messages' => $messages->values()->all(),
            'lastMessage' => $messages->last()['text'] ?? null,
            'lastMessageTime' => $messages->last()['timestamp'] ?? null,
            'isArchived' => (bool) ($conversation?->is_archived ?? false),
        ];
    }

    private function userCanAccessIncident(User $user, Incident $incident): bool
    {
        if (in_array($user->role, ['admin'], true)) {
            return true;
        }

        return $incident->assignments()
            ->where('responder_id', $user->id)
            ->exists();
    }

    private function inferHospitalCapabilities(Hospital $hospital): array
    {
        $capabilities = [];

        if ($hospital->type) {
            $capabilities[] = ucfirst($hospital->type);
        }

        if ($hospital->emergency_services) {
            $capabilities[] = '24/7 Emergency';
        }

        if ($hospital->capacity) {
            $capabilities[] = $hospital->capacity . ' beds';
        }

        return $capabilities;
    }

    private function normalizeStatuses($statuses): array
    {
        if (!$statuses) {
            return [];
        }

        if (is_string($statuses)) {
            $statuses = array_filter(array_map('trim', explode(',', $statuses)));
        }

        if (!is_array($statuses)) {
            return [];
        }

        $allowed = Incident::allowedStatuses();

        return array_values(array_intersect($allowed, $statuses));
    }
}
