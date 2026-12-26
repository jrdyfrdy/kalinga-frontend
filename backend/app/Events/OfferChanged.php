<?php

namespace App\Events;

use Illuminate\Broadcasting\InteractsWithSockets;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;

/** Tells one responder about the offer waiting for them, or that it is gone. */
class OfferChanged implements ShouldBroadcastNow
{
    use InteractsWithSockets;

    /** @param array<string, mixed>|null $offer */
    public function __construct(public int $responderId, public ?array $offer)
    {
    }

    public function broadcastOn(): array
    {
        return [new PrivateChannel("responder.{$this->responderId}.offers")];
    }

    public function broadcastAs(): string
    {
        return 'OfferChanged';
    }

    public function broadcastWith(): array
    {
        return ['offer' => $this->offer];
    }
}
