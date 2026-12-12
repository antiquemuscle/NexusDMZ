<?php

namespace App\Http\Middleware;

use App\Models\FieldClientKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every field API call carries the app's client key as a Bearer token
 * (instructor API section 2). The key is put on the request.
 */
class VerifyFieldClient
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $key = $token !== '' ? FieldClientKey::findLive($token) : null;
        if (! $key) {
            return response()->json(['format_version' => '1', 'error' => 'unauthenticated'], 401);
        }
        $key->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('field_client_key', $key);

        return $next($request);
    }
}
