<?php

namespace App\Http\Middleware;

use App\Models\SunKey;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Symfony\Component\HttpFoundation\Response;

/** A satellite's relay endpoint: signed with a live Sun key (same checks as schools and consoles). */
class VerifySunSignature
{
    use ChecksSignature;

    public function handle(Request $request, Closure $next): Response
    {
        [$key, $refusal] = $this->checkSignature($request, function (string $keyId) {
            $key = SunKey::where('key_id', $keyId)->whereNull('revoked_at')->first();

            return $key ? [$key, Crypt::decryptString($key->secret)] : null;
        }, $request->getPathInfo());
        if ($refusal) {
            return $refusal;
        }
        $key->forceFill(['last_used_at' => now()])->saveQuietly();

        return $next($request);
    }
}
