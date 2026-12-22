<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** A request for one responder to take an incident. See ADR 0002. */
class IncidentOffer extends Model
{
    public const PENDING = 'pending';
    public const ACCEPTED = 'accepted';
    public const DECLINED = 'declined';
    public const EXPIRED = 'expired';
    /** No longer needed: the incident closed or filled up, or the responder became unavailable. */
    public const CANCELLED = 'cancelled';

    protected $fillable = ['incident_id', 'responder_id', 'offered_by', 'status', 'expires_at', 'responded_at'];

    protected $casts = ['expires_at' => 'datetime', 'responded_at' => 'datetime'];

    public function incident(): BelongsTo
    {
        return $this->belongsTo(Incident::class);
    }

    public function responder(): BelongsTo
    {
        return $this->belongsTo(User::class, 'responder_id');
    }

    public function scopePending(Builder $query): void
    {
        $query->where('status', self::PENDING);
    }

    /** Ends a pending offer. False when it had already ended, so only one of two answers counts. */
    public function finish(string $status): bool
    {
        $finished = self::query()->whereKey($this->id)->pending()->update([
            'status' => $status,
            'responded_at' => in_array($status, [self::ACCEPTED, self::DECLINED], true) ? now() : null,
        ]) === 1;
        $this->refresh();

        return $finished;
    }
}
