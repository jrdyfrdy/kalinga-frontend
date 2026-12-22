<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class IncidentResponderAssignment extends Model
{
    use HasFactory;

    public const STATUS_ASSIGNED = 'assigned';
    public const STATUS_EN_ROUTE = 'en_route';
    public const STATUS_ON_SCENE = 'on_scene';
    public const STATUS_TRANSPORTING = 'transporting';
    public const STATUS_COMPLETED = 'completed';
    public const STATUS_CANCELLED = 'cancelled';

    /** How far a responder can get, in order, and the stage that gives the incident. */
    private const STAGES = [
        self::STATUS_ASSIGNED => Incident::STATUS_ACKNOWLEDGED,
        self::STATUS_EN_ROUTE => Incident::STATUS_EN_ROUTE,
        self::STATUS_ON_SCENE => Incident::STATUS_ON_SCENE,
        self::STATUS_TRANSPORTING => Incident::STATUS_TRANSPORTING,
    ];

    /**
     * @var array<int, string>
     */
    protected $fillable = [
        'incident_id',
        'responder_id',
        'status',
        'assigned_at',
        'acknowledged_at',
        'completed_at',
        'withdrawn_at',
        'last_contact_at',
        'contact_alerted_at',
        'notes',
    ];

    /**
     * @var array<string, string>
     */
    protected $casts = [
        'assigned_at' => 'datetime',
        'acknowledged_at' => 'datetime',
        'completed_at' => 'datetime',
        'withdrawn_at' => 'datetime',
        'last_contact_at' => 'datetime',
        'contact_alerted_at' => 'datetime',
    ];

    /**
     * The incident this assignment belongs to.
     */
    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    /**
     * The responder assigned to the incident.
     */
    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responder_id');
    }

    public function scopeActive(Builder $query): void
    {
        $query->whereNotIn('status', [self::STATUS_COMPLETED, self::STATUS_CANCELLED]);
    }

    /** Left before their part was finished. */
    public function scopeWithdrawn(Builder $query): void
    {
        $query->where('status', self::STATUS_CANCELLED)->whereNotNull('withdrawn_at');
    }

    /** The progress that belongs to a stage, or null for one a single responder cannot be at. */
    public static function progressAt(string $stage): ?string
    {
        return array_search($stage, self::STAGES, true) ?: null;
    }

    /** The stage the incident would be at if this responder were the furthest. Only while active. */
    public function stage(): string
    {
        return self::STAGES[$this->status];
    }

    /** Position in the order above, to compare with others. */
    public function step(): int
    {
        return (int) array_search($this->status, array_keys(self::STAGES), true);
    }

    public function isOutOfContact(): bool
    {
        return $this->isActive() && $this->contact_alerted_at !== null;
    }

    /**
     * Determine if the assignment is still active.
     */
    public function isActive(): bool
    {
        return !in_array($this->status, [self::STATUS_COMPLETED, self::STATUS_CANCELLED], true);
    }
}
