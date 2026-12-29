<?php

namespace App\Http\Middleware;

use App\Models\ProvisioningKey;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** The provisioning API (docs/api/provisioning.md): the suite's key as a Bearer token. */
class VerifyProvisioningKey
{
    public function handle(Request $request, Closure $next): Response
    {
        $token = (string) $request->bearerToken();
        $key = $token !== '' ? ProvisioningKey::findLive($token) : null;
        if (! $key) {
            return response()->json(['format_version' => '1', 'error' => 'unauthenticated'], 401);
        }
        $key->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('provisioning_key', $key);

        return $next($request);
    }
}
