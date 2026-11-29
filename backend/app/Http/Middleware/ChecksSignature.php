<?php

namespace App\Http\Middleware;

use App\Support\Signature;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;

/**
 * The checks every signed request passes (docs/api/intake.md, console.md):
 * all four headers, a timestamp within five minutes, a nonce never seen
 * before, and the signature made with the key's secret.
 */
trait ChecksSignature
{
    /**
     * @param  callable(string): ?array{0: object, 1: string}  $findKey  the key id to [key, secret], or null when unknown, revoked or suspended
     * @return array{0: object|null, 1: JsonResponse|null}
     */
    protected function checkSignature(Request $request, callable $findKey, string $signedPath): array
    {
        $keyId = (string) $request->header('X-NexusDMZ-Key');
        $timestamp = (string) $request->header('X-NexusDMZ-Timestamp');
        $nonce = (string) $request->header('X-NexusDMZ-Nonce');
        $signature = (string) $request->header('X-NexusDMZ-Signature');
        $refuse = fn (string $why) => [null, response()->json(['error' => $why], 401)];

        if ($keyId === '' || $timestamp === '' || $nonce === '' || $signature === '') {
            return $refuse('unsigned');
        }
        if (! ctype_digit($timestamp) || abs(time() - (int) $timestamp) > Signature::WINDOW_SECONDS) {
            return $refuse('stale_timestamp');
        }
        if (strlen($nonce) < 16 || strlen($nonce) > 64) {
            return $refuse('bad_nonce');
        }
        $found = $findKey($keyId);
        if (! $found) {
            return $refuse('unknown_key');
        }
        [$key, $secret] = $found;
        $expected = Signature::make($secret, $timestamp, $nonce, $request->method(), $signedPath, $request->getContent());
        if (! hash_equals($expected, $signature)) {
            return $refuse('bad_signature');
        }
        // A nonce is good once inside the window.
        if (! Cache::add("dmz:nonce:{$keyId}:{$nonce}", 1, Signature::WINDOW_SECONDS * 2)) {
            return $refuse('replayed');
        }

        return [$key, null];
    }
}
