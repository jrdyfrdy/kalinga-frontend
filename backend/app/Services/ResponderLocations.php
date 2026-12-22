<?php

namespace App\Services;

use App\Models\User;
use Illuminate\Support\Facades\Cache;

/** Where on-duty responders are. Only the latest position is kept, and it expires by itself. */
class ResponderLocations
{
    private const MINUTES_KEPT = 5;

    /** Input comes from a phone: anything unusable is ignored. */
    public function remember(User $responder, mixed $latitude, mixed $longitude): void
    {
        if (!$responder->isResponderAvailable()) {
            $this->forget($responder);

            return;
        }
        if (!is_numeric($latitude) || !is_numeric($longitude) || abs($latitude) > 90 || abs($longitude) > 180) {
            return;
        }

        Cache::put($this->key($responder), [
            'latitude' => (float) $latitude,
            'longitude' => (float) $longitude,
            'updated_at' => now()->toIso8601String(),
        ], now()->addMinutes(self::MINUTES_KEPT));
    }

    /** @return array{latitude: float, longitude: float, updated_at: string}|null */
    public function of(User|int $responder): ?array
    {
        return Cache::get($this->key($responder));
    }

    public function forget(User $responder): void
    {
        Cache::forget($this->key($responder));
    }

    private function key(User|int $responder): string
    {
        return 'responder_current_location:'.($responder instanceof User ? $responder->id : $responder);
    }
}
