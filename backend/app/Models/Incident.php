<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Incident extends Model
{
    public const STATUS_REPORTED = 'reported';
    public const STATUS_ACKNOWLEDGED = 'acknowledged';
    public const STATUS_EN_ROUTE = 'en_route';
    public const STATUS_ON_SCENE = 'on_scene';
    public const STATUS_TRANSPORTING = 'transporting';
    public const STATUS_RESOLVED = 'resolved';
    public const STATUS_CANCELLED = 'cancelled';

    /** What a patient can say about their own SOS. */
    public const SAFE = 'safe';
    public const FALSE_ALARM = 'false_alarm';

    /** Roles that may see every incident. Everyone else sees only the ones they reported. */
    public const STAFF_ROLES = ['admin', 'responder', 'logistics'];

    /**
     * @return array<int, string>
     */
    public static function allowedStatuses(): array
    {
        return [
            self::STATUS_REPORTED,
            self::STATUS_ACKNOWLEDGED,
            self::STATUS_EN_ROUTE,
            self::STATUS_ON_SCENE,
            self::STATUS_TRANSPORTING,
            self::STATUS_RESOLVED,
            self::STATUS_CANCELLED,
        ];
    }

    protected $fillable = [
        'type',
        'location',
        'latlng',
        'description',
        'user_id',
        'conversation_id',
        'status',
        'assigned_responder_id',
        'assigned_at',
        'completed_at',
        'responders_required',
        'metadata',
    ];

    protected $casts = [
        'assigned_at' => 'datetime',
        'completed_at' => 'datetime',
        'metadata' => 'array',
        'dispatch_alerted_at' => 'datetime',
        'support_requested_at' => 'datetime',
        'safe_reported_at' => 'datetime',
    ];

    public function scopeVisibleTo(Builder $query, User $user): void
    {
        if (!in_array($user->role, self::STAFF_ROLES, true)) {
            $query->where('user_id', $user->id);
        }
    }

    public function isVisibleTo(User $user): bool
    {
        return in_array($user->role, self::STAFF_ROLES, true) || $this->user_id === $user->id;
    }

    public function scopeOpen(Builder $query): void
    {
        $query->whereNotIn('status', [self::STATUS_RESOLVED, self::STATUS_CANCELLED]);
    }

    public function isOpen(): bool
    {
        return !in_array($this->status, [self::STATUS_RESOLVED, self::STATUS_CANCELLED], true);
    }

    /**
     * Leaves out incidents nobody has touched for 12 hours. Some are never closed, and a new SOS
     * must not disappear into one of those.
     */
    public function scopeRecentlyActive(Builder $query): void
    {
        $query->where('updated_at', '>=', now()->subHours(12));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function assignedResponder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'assigned_responder_id');
    }

    public function conversation(): BelongsTo
    {
        return $this->belongsTo(Conversation::class);
    }

    public function assignments(): HasMany
    {
        return $this->hasMany(IncidentResponderAssignment::class);
    }

    public function activeAssignments(): HasMany
    {
        return $this->assignments()->active();
    }

    public function statusUpdates(): HasMany
    {
        return $this->hasMany(IncidentStatusUpdate::class)->orderByDesc('created_at');
    }

    public function patientCareReports(): HasMany
    {
        return $this->hasMany(PatientCareReport::class);
    }

    public function latestStatusUpdate(): HasOne
    {
        return $this->hasOne(IncidentStatusUpdate::class)->latestOfMany();
    }

    public function getRespondersAssignedCountAttribute(): int
    {
        return $this->assignments()->count();
    }

    public function getIsFulfilledAttribute(): bool
    {
        if ($this->responders_required <= 0) {
            return false;
        }

        return $this->countResponders() >= $this->responders_required;
    }

    public function offers(): HasMany
    {
        return $this->hasMany(IncidentOffer::class);
    }

    public function pendingOffers(): HasMany
    {
        return $this->offers()->pending()->where('expires_at', '>', now());
    }

    /** @return array{kind: string, note: string|null, reported_at: string}|null null unless the patient says they are safe */
    public function describeSafeReport(): ?array
    {
        return $this->safe_report === null ? null : [
            'kind' => $this->safe_report,
            'note' => $this->safe_report_note,
            'reported_at' => $this->safe_reported_at->toIso8601String(),
        ];
    }

    public function clearSafeReport(): void
    {
        $this->safe_report = null;
        $this->safe_report_note = null;
        $this->safe_reported_at = null;
    }

    /** Kilometres in a straight line, or null when the incident has no usable position. */
    public function distanceTo(float $lat, float $lng): ?float
    {
        $position = explode(',', (string) $this->latlng);
        if (count($position) !== 2 || !is_numeric(trim($position[0])) || !is_numeric(trim($position[1]))) {
            return null;
        }

        [$ownLat, $ownLng] = array_map('floatval', $position);
        $a = sin(deg2rad($ownLat - $lat) / 2) ** 2
            + cos(deg2rad($lat)) * cos(deg2rad($ownLat)) * sin(deg2rad($ownLng - $lng) / 2) ** 2;

        return 6371 * 2 * atan2(sqrt($a), sqrt(1 - $a));
    }

    /** Whoever has got furthest. Between equals, whoever joined first. */
    public function furthestAssignment(): ?IncidentResponderAssignment
    {
        return $this->activeAssignments()
            ->with('responder:id,name,phone,profile_image,role')
            ->oldest('assigned_at')
            ->oldest('id')
            ->get()
            ->sortByDesc(fn (IncidentResponderAssignment $assignment) => $assignment->step())
            ->first();
    }

    /** How many more responders to look for now. */
    public function respondersWanted(): int
    {
        // The patient has left the scene, so only an explicit request still counts.
        $isLeaving = $this->status === self::STATUS_TRANSPORTING && !$this->support_requested_at;
        if (!$this->isOpen() || $isLeaving) {
            return 0;
        }

        return max(0, max(1, (int) $this->responders_required) - $this->activeAssignments()->count());
    }

    /**
     * More responders are wanted, and the last search found nobody who could go. An incident nobody
     * has touched for 12 hours is no longer offered, and is not an alert any more either.
     */
    public function needsDispatcher(): bool
    {
        return $this->dispatch_alerted_at !== null
            && $this->respondersWanted() > 0
            && $this->updated_at->gte(now()->subHours(12));
    }

    /** Who is on it now or, once it is closed, who saw it through. */
    public function countResponders(): int
    {
        return $this->assignments
            ->filter(fn (IncidentResponderAssignment $assignment) => $assignment->isActive()
                || (!$this->isOpen() && $assignment->status === IncidentResponderAssignment::STATUS_COMPLETED))
            ->count();
    }

    public function isAvailable(): bool
    {
        return $this->status === self::STATUS_REPORTED;
    }
}
