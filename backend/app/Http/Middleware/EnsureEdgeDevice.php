<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Lets in only our scanner device, which sends a shared key. With no key set, nobody gets in. */
class EnsureEdgeDevice
{
    public function handle(Request $request, Closure $next): Response
    {
        $key = (string) config('services.edge.key');

        if ($key === '' || !hash_equals($key, (string) $request->header('X-Edge-Key'))) {
            return response()->json(['message' => 'Unauthorized edge device.'], 401);
        }

        return $next($request);
    }
}
