<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\Incident;
use App\Services\SosService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

class SosController extends Controller
{
    /** Deliberately unvalidated: SosService drops bad details so that an SOS is never refused. */
    public function store(Request $request, SosService $sos): JsonResponse
    {
        return response()->json(['data' => $sos->record($request->user(), $request->all())->toArray()], 201);
    }

    public function reportSafe(Request $request, Incident $incident, SosService $sos): JsonResponse
    {
        $validated = $request->validate([
            'kind' => ['required', Rule::in([Incident::SAFE, Incident::FALSE_ALARM])],
            'note' => ['nullable', 'string', 'max:400'],
        ]);

        $incident = $sos->reportSafe($incident, $request->user(), $validated['kind'], $validated['note'] ?? null);

        return response()->json(['data' => $incident->describeSafeReport()]);
    }

    public function stillNeedsHelp(Request $request, Incident $incident, SosService $sos): JsonResponse
    {
        return response()->json([
            'data' => $sos->stillNeedsHelp($incident, $request->user())->describeSafeReport(),
        ]);
    }
}
