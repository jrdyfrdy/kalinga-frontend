<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\IncidentOfferResource;
use App\Models\User;
use App\Services\OfferService;
use App\Services\ResponderContact;
use App\Services\ResponderLocations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/** The check-in every open app sends every 30 seconds. It also keeps offers moving and notices who has gone silent. */
class PresenceController extends Controller
{
    private const TTL_SECONDS = 90;

    public function __construct(
        private OfferService $offers,
        private ResponderLocations $locations,
        private ResponderContact $contact
    ) {
    }

    public function heartbeat(Request $request): JsonResponse
    {
        $user = $request->user();

        Cache::put(User::presenceCacheKey($user->id), now()->timestamp, now()->addSeconds(self::TTL_SECONDS));
        if ($user->role === 'responder') {
            $this->locations->remember($user, $request->input('latitude'), $request->input('longitude'));
            $this->contact->heardFrom($user);
        }

        $this->contact->alertSilent();
        $this->offers->sweep(wait: false);
        $offer = $user->role === 'responder' ? $this->offers->pendingFor($user) : null;

        return response()->json([
            'ok' => true,
            'expires_in' => self::TTL_SECONDS,
            // Whether this person's app should send their location with its check-ins.
            'share_location' => $user->isResponderAvailable(),
            'offer' => $offer ? new IncidentOfferResource($offer) : null,
        ]);
    }

    public function offline(Request $request): JsonResponse
    {
        $user = $request->user();

        Cache::forget(User::presenceCacheKey($user->id));
        if ($user->role === 'responder') {
            $this->locations->forget($user);
            $this->offers->sweep();
        }

        return response()->json(['ok' => true]);
    }
}
