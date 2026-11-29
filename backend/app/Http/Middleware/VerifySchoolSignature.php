<?php

namespace App\Http\Middleware;

use App\Models\SchoolKey;
use App\Services\Keys;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every intake request must be signed with a live school key (Signature),
 * within five minutes of its timestamp, and its nonce never seen before
 * (no replays). The school is put on the request as "dmz_school".
 */
class VerifySchoolSignature
{
    use ChecksSignature;

    public function __construct(private Keys $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        [$key, $refusal] = $this->checkSignature($request, function (string $keyId) {
            $key = SchoolKey::with('school')->where('key_id', $keyId)->first();

            return $key && ! $key->revoked_at && $key->school->status === 'active' ? [$key, $this->keys->secret($key)] : null;
        }, $request->getPathInfo());
        if ($refusal) {
            return $refusal;
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('dmz_school', $key->school);

        return $next($request);
    }
}
