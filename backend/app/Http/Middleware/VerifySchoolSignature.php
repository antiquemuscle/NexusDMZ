<?php

namespace App\Http\Middleware;

use App\Models\SchoolKey;
use App\Services\Keys;
use App\Support\Signature;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every intake request must be signed with a live school key (Signature),
 * within five minutes of its timestamp, and its nonce never seen before
 * (no replays). The school is put on the request as "dmz_school".
 */
class VerifySchoolSignature
{
    public function __construct(private Keys $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        $keyId = (string) $request->header('X-NexusDMZ-Key');
        $timestamp = (string) $request->header('X-NexusDMZ-Timestamp');
        $nonce = (string) $request->header('X-NexusDMZ-Nonce');
        $signature = (string) $request->header('X-NexusDMZ-Signature');

        $refuse = fn (string $why, int $status = 401) => response()->json(['error' => $why], $status);

        if ($keyId === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return $refuse('unsigned');
        }
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > Signature::WINDOW_SECONDS) {
            return $refuse('stale_timestamp');
        }
        if (strlen($nonce) < 16 || strlen($nonce) > 64) {
            return $refuse('bad_nonce');
        }
        $key = SchoolKey::with('school')->where('key_id', $keyId)->first();
        if (! $key || $key->revoked_at || $key->school->status !== 'active') {
            return $refuse('unknown_key');
        }
        $expected = Signature::make($this->keys->secret($key), $timestamp, $nonce, $request->method(), $request->getPathInfo(), $request->getContent());
        if (! hash_equals($expected, $signature)) {
            return $refuse('bad_signature');
        }
        // A nonce is good once inside the window.
        if (! Cache::add("dmz:nonce:{$keyId}:{$nonce}", 1, Signature::WINDOW_SECONDS * 2)) {
            return $refuse('replayed');
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();
        $request->attributes->set('dmz_school', $key->school);

        return $next($request);
    }
}
