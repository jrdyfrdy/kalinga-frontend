<?php

namespace App\Http\Controllers\Api;

use App\Events\IncidentUpdated;
use App\Events\MessageSent;
use App\Http\Controllers\Controller;
use App\Models\Conversation;
use App\Models\Incident;
use App\Models\Message;
use App\Models\User;
use App\Services\IncidentIntelService;
use App\Services\MessageNLPService;
use App\Services\SosService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class ChatController extends Controller
{
    public function __construct(
        private IncidentIntelService $incidentIntelService,
        private MessageNLPService $nlpService,
        private SosService $sosService
    ) {
    }

    public function getConversations(Request $request)
    {
        $user = $request->user();
        $conversations = Conversation::query()
            ->with([
                'user1:id,name,role,profile_image',
                'user2:id,name,role,profile_image',
                'lastMessage:id,message,sender_id,receiver_id,conversation_id,created_at',
            ])
            ->where(function ($query) use ($user) {
                $query->where('user_id1', $user->id)
                    ->orWhere('user_id2', $user->id);
            })
            ->orderByDesc('updated_at')
            ->get();

        $conversationIds = $conversations->pluck('id')->filter()->all();

        // Get active incident for each conversation (non-archived incidents only)
        $activeIncidentsByConversation = Incident::query()
            ->whereIn('conversation_id', $conversationIds)
            ->whereNotIn('status', [Incident::STATUS_RESOLVED, Incident::STATUS_CANCELLED])
            ->orderBy('created_at') // keyBy keeps the last one, so the newest wins
            ->orderBy('id')
            ->get()
            ->keyBy('conversation_id');

        // Only fetch messages that belong to active (non-archived) incidents
        // or messages without an incident_id (legacy/general chat)
        $messagesByConversation = Message::query()
            ->with([
                'sender:id,name,role',
                'receiver:id,name,role',
            ])
            ->whereIn('conversation_id', $conversationIds)
            ->where(function ($query) {
                // Include messages without incident (legacy)
                $query->whereNull('incident_id')
                    // Or messages from non-archived incidents
                    ->orWhereHas('incident', function ($incidentQuery) {
                        $incidentQuery->whereNotIn('status', [
                            Incident::STATUS_RESOLVED,
                            Incident::STATUS_CANCELLED,
                        ]);
                    });
            })
            ->orderBy('created_at')
            ->get()
            ->groupBy('conversation_id');

        $normalized = $conversations
            ->map(function (Conversation $conversation) use ($user, $messagesByConversation, $activeIncidentsByConversation) {
                $otherUser = $conversation->user_id1 === $user->id
                    ? $conversation->user2
                    : $conversation->user1;

                if (!$otherUser) {
                    return null;
                }

                $participantPayload = [
                    'id' => $otherUser->id,
                    'name' => $otherUser->name,
                    'role' => $otherUser->role,
                    'avatar' => $otherUser->profile_image,
                    'profile_image' => $otherUser->profile_image,
                ];

                $selfUser = $conversation->user_id1 === $user->id
                    ? $conversation->user1
                    : $conversation->user2;

                $selfPayload = $selfUser ? [
                    'id' => $selfUser->id,
                    'name' => $selfUser->name,
                    'role' => $selfUser->role,
                    'avatar' => $selfUser->profile_image,
                    'profile_image' => $selfUser->profile_image,
                ] : null;

                // Get active incident for this conversation (if any)
                $activeIncident = $activeIncidentsByConversation[$conversation->id] ?? null;

                $messages = ($messagesByConversation[$conversation->id] ?? collect())
                    ->map(function (Message $message) {
                        return [
                            'id' => $message->id,
                            'text' => $message->message,
                            'senderId' => $message->sender_id,
                            'receiverId' => $message->receiver_id,
                            'sender' => $message->sender?->name,
                            'senderRole' => $message->sender?->role,
                            'timestamp' => optional($message->created_at)->toIso8601String(),
                            'isRead' => true,
                            'isSystemMessage' => false,
                            'incidentId' => $message->incident_id,
                        ];
                    })
                    ->values();

                $lastMessage = $messages->last();

                return [
                    'id' => $conversation->id,
                    'conversationId' => $conversation->id,
                    'participant' => $participantPayload,
                    'participants' => array_values(array_filter([$participantPayload, $selfPayload])),
                    'category' => $this->mapCategory($otherUser->role ?? null),
                    'unreadCount' => 0,
                    'isArchived' => (bool) $conversation->is_archived,
                    // Include active incident ID for incident-scoped messaging
                    'activeIncidentId' => $activeIncident?->id,
                    'incidentStatus' => $activeIncident?->status,
                    'lastMessage' => $lastMessage['text'] ?? $conversation->lastMessage?->message,
                    'lastMessageTime' => $lastMessage['timestamp']
                        ?? optional($conversation->lastMessage?->created_at)->toIso8601String(),
                    'messages' => $messages,
                ];
            })
            ->filter()
            ->values();

        if ($normalized->isEmpty()) {
            return response()->json(['data' => []]);
        }

        return response()->json([
            'data' => $normalized->sortByDesc('lastMessageTime')->values(),
        ]);
    }

    public function getMessages(Request $request, int $otherUserId)
    {
        $user = $request->user();
        $incidentId = $request->query('incident_id');
        $conversationId = $request->query('conversation_id');

        $query = Message::with([
            'sender:id,name,role',
            'receiver:id,name,role',
        ])
            ->whereNull('group_id');

        // STRICT INCIDENT SCOPING: If incident_id is provided, ONLY return messages for that incident.
        // This prevents archived/closed incident messages from appearing in new conversations.
        if ($incidentId) {
            $incidentId = (int) $incidentId;

            // Verify the incident exists and is not resolved/cancelled if strict isolation is needed
            $incident = Incident::find($incidentId);
            if (!$incident) {
                return response()->json(['data' => []]);
            }

            abort_unless($incident->isVisibleTo($user), 403);

            // Strictly filter by incident_id only - no fallback to user pair
            $query->where('incident_id', $incidentId);
        } elseif ($conversationId) {
            $conversation = Conversation::find((int) $conversationId);
            abort_if($conversation && !$this->canReadConversation($conversation, $user), 403);

            // If conversation_id is provided without incident_id, filter by conversation
            // but exclude messages from archived/resolved incidents
            $query->where('conversation_id', (int) $conversationId)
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
            // Legacy fallback: filter by user pair but exclude messages from archived incidents
            $query->where(function ($q) use ($user, $otherUserId) {
                $q->where(function ($inner) use ($user, $otherUserId) {
                    $inner->where('sender_id', $user->id)
                        ->where('receiver_id', $otherUserId);
                })->orWhere(function ($inner) use ($user, $otherUserId) {
                    $inner->where('sender_id', $otherUserId)
                        ->where('receiver_id', $user->id);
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

        $messages = $query
            ->orderBy('created_at')
            ->limit(500)
            ->get()
            ->map(function (Message $message) use ($user) {
                return [
                    'id' => $message->id,
                    'text' => $message->message,
                    'senderId' => $message->sender_id,
                    'receiverId' => $message->receiver_id,
                    'sender' => $message->sender?->name,
                    'senderRole' => $message->sender?->role,
                    'timestamp' => optional($message->created_at)->toIso8601String(),
                    'isRead' => true,
                    'isSystemMessage' => false,
                    'isOwn' => $message->sender_id === $user->id,
                    'incidentId' => $message->incident_id,
                ];
            });

        return response()->json([
            'data' => $messages,
        ]);
    }

    public function sendMessage(Request $request)
    {
        $user = $request->user();

        $validated = $request->validate([
            'receiver_id' => ['required', 'integer', 'exists:users,id'],
            'message' => ['required_without:group_id', 'nullable', 'string'],
            'group_id' => ['nullable', 'integer', 'exists:groups,id'],
            'emergency_payload' => ['nullable', 'array'],
            'incident_id' => ['nullable', 'integer', 'exists:incidents,id'],
        ]);

        if ((int) $validated['receiver_id'] === $user->id && empty($validated['group_id'])) {
            throw ValidationException::withMessages([
                'receiver_id' => 'You cannot send a direct message to yourself.',
            ]);
        }
        $receiverId = (int) $validated['receiver_id'];
        $groupId = $validated['group_id'] ?? null;
        $emergencyPayload = $validated['emergency_payload'] ?? null;

        $conversationId = null;
        $conversationModel = null;
        $incidentId = $validated['incident_id'] ?? null;
        $incident = null;

        if (!$groupId) {
            $conversationModel = $this->firstOrCreateConversation($user->id, $receiverId);
            $conversationId = $conversationModel->id;
        }

        // Recorded before anything else, so that no later failure can lose it.
        $sosReceipt = null;
        if (!empty($emergencyPayload) && $user->role === 'patient') {
            $sosReceipt = $this->sosService->record(
                $user,
                $emergencyPayload + ['description' => $validated['message'] ?? null],
                $groupId ? null : User::find($receiverId),
                $conversationModel,
            );
            $incident = $sosReceipt->incident;
            $incidentId = $incident->id;
        }

        if (!$sosReceipt && $incidentId && !$conversationId) {
            throw ValidationException::withMessages([
                'conversation_id' => 'Incident-scoped messages require a direct conversation.',
            ]);
        }

        if (!$sosReceipt && $incidentId) {
            $incident = Incident::query()->find($incidentId);

            if (!$incident) {
                throw ValidationException::withMessages([
                    'incident_id' => 'Incident not found.',
                ]);
            }

            abort_unless($incident->isVisibleTo($user), 403);

            if ($conversationId && $incident->conversation_id && (int) $incident->conversation_id !== (int) $conversationId) {
                throw ValidationException::withMessages([
                    'conversation_id' => 'Conversation does not match the specified incident.',
                ]);
            }

            if ($conversationId && !$incident->conversation_id) {
                $incident->conversation_id = $conversationId;
                $incident->save();
            } elseif (!$conversationId && $incident->conversation_id) {
                $conversationId = $incident->conversation_id;
            }
        }

        $message = Message::create([
            'message' => $validated['message'] ?? null,
            'sender_id' => $user->id,
            'receiver_id' => $groupId ? null : $receiverId,
            'group_id' => $groupId,
            'conversation_id' => $conversationId,
            'incident_id' => $incidentId,
        ]);

        if ($conversationId) {
            Conversation::whereKey($conversationId)->update([
                'last_message_id' => $message->id,
            ]);
        } elseif ($groupId) {
            DB::table('groups')
                ->where('id', $groupId)
                ->update(['last_message_id' => $message->id]);
        }

        $message->load(['sender:id,name,role,profile_image', 'receiver:id,name,role,profile_image']);

        if (!$incident && $conversationId) {
            $incident = Incident::query()
                ->where('conversation_id', $conversationId)
                ->whereNotIn('status', [Incident::STATUS_RESOLVED, Incident::STATUS_CANCELLED])
                ->latest('created_at')
                ->first();

            if ($incident && !$incidentId) {
                $incidentId = $incident->id;
                $message->incident_id = $incidentId;
                $message->save();
            }
        }

        if ($incidentId && !$message->incident_id) {
            $message->incident_id = $incidentId;
            $message->save();
        }

        // Run NLP analysis on the message for urgency detection
        $nlpAnalysis = null;
        if ($incident && !$incident->wasRecentlyCreated && optional($message->sender)->role === 'patient') {
            // Perform NLP analysis
            $nlpAnalysis = $this->nlpService->quickUrgencyCheck($message->message ?? '');
            
            // Update incident metadata with NLP insights
            $updatedInsights = $this->incidentIntelService->updateFromMessage($incident, $message);

            // Store NLP analysis in incident metadata
            if ($nlpAnalysis && ($nlpAnalysis['score'] ?? 0) >= 50) {
                $metadata = is_array($incident->metadata) ? $incident->metadata : [];
                $metadata['nlp_analysis'] = [
                    'urgency' => $nlpAnalysis,
                    'analyzed_at' => now()->toIso8601String(),
                    'message_id' => $message->id,
                ];
                
                // If urgency is critical/high, flag for escalation
                if ($nlpAnalysis['requires_immediate_attention'] ?? false) {
                    $metadata['escalation_flag'] = true;
                    $metadata['escalation_reason'] = 'AI detected high urgency: ' . implode(', ', $nlpAnalysis['keywords_found'] ?? []);
                }
                
                $incident->metadata = $metadata;
                $incident->save();
            }

            if ($updatedInsights || ($nlpAnalysis && ($nlpAnalysis['score'] ?? 0) >= 50)) {
                broadcast(new IncidentUpdated($incident))->toOthers();
            }
        }

        $senderPayload = $message->sender ? [
            'id' => $message->sender->id,
            'name' => $message->sender->name,
            'role' => $message->sender->role,
            'avatar' => $message->sender->profile_image,
            'profile_image' => $message->sender->profile_image,
        ] : null;

        $receiverPayload = $message->receiver ? [
            'id' => $message->receiver->id,
            'name' => $message->receiver->name,
            'role' => $message->receiver->role,
            'avatar' => $message->receiver->profile_image,
            'profile_image' => $message->receiver->profile_image,
        ] : null;

        $participant = $receiverPayload ?? $senderPayload;

        $timestamp = optional($message->created_at)->toIso8601String();

        $messagePayload = [
            'id' => $message->id,
            'text' => $message->message,
            'senderId' => $message->sender_id,
            'receiverId' => $message->receiver_id,
            'sender' => $message->sender?->name,
            'timestamp' => $timestamp,
            'isRead' => false,
            'isSystemMessage' => false,
            'nlp' => $nlpAnalysis ? [
                'urgency_level' => $nlpAnalysis['level'] ?? 'low',
                'urgency_score' => $nlpAnalysis['score'] ?? 0,
                'requires_attention' => $nlpAnalysis['requires_immediate_attention'] ?? false,
                'keywords' => $nlpAnalysis['keywords_found'] ?? [],
            ] : null,
        ];

        $conversationPayload = [
            'id' => $conversationId ?? 'user-' . ($participant['id'] ?? 'unknown'),
            'conversationId' => $conversationId,
            'incident_id' => $incidentId,
            'participant' => $participant,
            'participants' => collect([$senderPayload, $receiverPayload])->filter()->values()->all(),
            'sender' => $senderPayload,
            'receiver' => $receiverPayload,
            'category' => $this->mapCategory($participant['role'] ?? null),
            'unreadCount' => 0,
            'isArchived' => (bool) ($conversationModel?->is_archived ?? false),
            'lastMessage' => $message->message,
            'lastMessageTime' => $timestamp,
            'messages' => [$messagePayload],
        ];

        // Broadcast should never block DB writes; swallow transport errors
        try {
            broadcast(new MessageSent(
                message: $messagePayload,
                conversation: $conversationPayload,
                senderId: $user->id,
                receiverId: $groupId ? null : $receiverId,
                groupId: $groupId,
            ));
        } catch (\Throwable $e) {
            report($e);
        }

        $responseData = array_merge($messagePayload, [
            'isOwn' => true,
            'conversationId' => $conversationId,
            'participant' => $conversationPayload['participant'],
            'participants' => $conversationPayload['participants'],
            'receiver' => $receiverPayload,
            'sender' => $senderPayload,
        ]);

        if ($sosReceipt) {
            $responseData['sos'] = $sosReceipt->toArray();
        }

        return response()->json([
            'data' => $responseData,
        ], 201);
    }

    private function canReadConversation(Conversation $conversation, User $user): bool
    {
        return in_array($user->id, [(int) $conversation->user_id1, (int) $conversation->user_id2], true)
            || Incident::where('conversation_id', $conversation->id)->visibleTo($user)->exists();
    }

    public function deleteMessage(Request $request, int $messageId)
    {
        $user = $request->user();

        $message = Message::where('id', $messageId)
            ->where(function ($query) use ($user) {
                $query->where('sender_id', $user->id)
                    ->orWhere('receiver_id', $user->id);
            })
            ->firstOrFail();

        $message->delete();

        return response()->json([
            'status' => 'deleted',
        ]);
    }

    private function firstOrCreateConversation(int $userId, int $otherUserId): Conversation
    {
        $ids = collect([$userId, $otherUserId])->sort()->values();
        $conversation = Conversation::query()
            ->where('user_id1', $ids[0])
            ->where('user_id2', $ids[1])
            ->where('is_archived', 'false')
            ->first();

        if ($conversation) {
            return $conversation;
        }

        return Conversation::create([
            'user_id1' => $ids[0],
            'user_id2' => $ids[1],
            'is_archived' => 'false',
        ]);
    }

    private function mapCategory(?string $role): string
    {
        return match ($role) {
            'patient' => 'Patient',
            'responder' => 'Responder',
            'admin' => 'Admin',
            'logistics' => 'Logistics',
            default => 'General',
        };
    }
}
