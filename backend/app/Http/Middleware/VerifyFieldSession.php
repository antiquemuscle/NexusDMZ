<?php

namespace App\Http\Middleware;

use App\Models\FieldClientKey;
use App\Models\FieldSession;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The signed-in instructor (X-Field-Session, from POST /v1/field/session),
 * on the same client key it was started on. Each call keeps it alive; 15
 * minutes without one, or 12 hours in all, ends it.
 */
class VerifyFieldSession
{
    public function handle(Request $request, Closure $next): Response
    {
        /** @var FieldClientKey $key */
        $key = $request->attributes->get('field_client_key');
        $token = (string) $request->header('X-Field-Session', '');
        $session = $token !== '' ? FieldSession::findLive($token, $key) : null;
        if (! $session) {
            return response()->json(['format_version' => '1', 'error' => 'session_expired'], 401);
        }
        $session->forceFill(['last_seen_at' => now()])->saveQuietly();
        $request->attributes->set('field_session', $session);

        return $next($request);
    }
}
