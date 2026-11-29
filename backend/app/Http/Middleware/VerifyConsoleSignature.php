<?php

namespace App\Http\Middleware;

use App\Models\ConsoleKey;
use App\Services\Keys;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Every console request is signed with a live console key, as intake is,
 * except that the signed path includes the query string exactly as sent
 * (console reads carry their position and user there). The console is put
 * on the request as "dmz_console".
 */
class VerifyConsoleSignature
{
    use ChecksSignature;

    public function __construct(private Keys $keys) {}

    public function handle(Request $request, Closure $next): Response
    {
        [$key, $refusal] = $this->checkSignature($request, function (string $keyId) {
            $key = ConsoleKey::with('console')->where('key_id', $keyId)->first();

            return $key && ! $key->revoked_at && $key->console->status === 'active' ? [$key, $this->keys->secret($key)] : null;
        }, $request->getRequestUri());
        if ($refusal) {
            return $refusal;
        }

        $key->forceFill(['last_used_at' => now()])->saveQuietly();
        $key->console->forceFill(['last_request_at' => now()])->saveQuietly();
        $request->attributes->set('dmz_console', $key->console);

        return $next($request);
    }
}
