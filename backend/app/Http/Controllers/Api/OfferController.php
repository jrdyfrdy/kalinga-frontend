<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Http\Resources\IncidentAssignmentResource;
use App\Http\Resources\IncidentResource;
use App\Models\IncidentOffer;
use App\Services\OfferService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class OfferController extends Controller
{
    public function __construct(private OfferService $offers)
    {
    }

    public function accept(Request $request, IncidentOffer $offer): JsonResponse
    {
        $assignment = $this->offers->accept($offer, $request->user());

        return response()->json([
            'incident' => IncidentResource::withDetails($assignment->incident)->resolve(),
            'assignment' => new IncidentAssignmentResource($assignment),
        ]);
    }

    public function decline(Request $request, IncidentOffer $offer): JsonResponse
    {
        $this->offers->decline($offer, $request->user());

        return response()->json(['ok' => true]);
    }
}
