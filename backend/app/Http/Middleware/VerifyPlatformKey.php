<?php

namespace App\Http\Middleware;

use App\Models\PlatformKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Enrollment platforms sign in with a Bearer platform key over HTTPS
 * (round 3 decision 67). The key and its platform are put on the request.
 */
class VerifyPlatformKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $key = $token !== '' ? PlatformKey::findLive($token) : null;
        if (! $key) {
            return response()->json(['format_version' => '1', 'error' => 'unauthenticated'], 401);
        }
        $key->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('dmz_platform_key', $key);

        return $next($request);
    }
}
