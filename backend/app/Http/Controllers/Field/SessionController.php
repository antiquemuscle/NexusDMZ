<?php

namespace App\Http\Controllers\Field;

use App\Models\AuditEntry;
use App\Models\FieldClientKey;
use App\Models\FieldSession;
use App\Models\Instructor;
use App\Services\Field\InstructorSignIn;
use App\Services\Field\SignInRefused;
use Illuminate\Http\Request;

/** Instructor API 4.1: sign in, sign out, and who is signed in. */
class SessionController
{
    public function store(Request $request, InstructorSignIn $signIn)
    {
        $data = $request->validate(['email' => ['required', 'string', 'max:255'], 'password' => ['required', 'string', 'max:255'], 'totp' => ['required', 'string', 'max:12']]);
        /** @var FieldClientKey $key */
        $key = $request->attributes->get('field_client_key');
        try {
            $instructor = $signIn->attempt($data['email'], $data['password'], $data['totp'], "client {$key->prefix}");
        } catch (SignInRefused $e) {
            $body = ['format_version' => '1', 'error' => $e->error];
            if ($e->retryAfter !== null) {
                $body['retry_after'] = $e->retryAfter;
            }

            return response()->json($body, $e->status, $e->retryAfter !== null ? ['Retry-After' => (string) $e->retryAfter] : []);
        }
        if ($instructor->isExternal() && in_array($key->kind, FieldClientKey::INTERNAL_ONLY, true)) {
            AuditEntry::record('instructor_sign_in_refused', "instructor {$instructor->uid}", ['reason' => 'client_not_allowed', 'client' => $key->kind], 'sign-in');

            return response()->json(['format_version' => '1', 'error' => 'client_not_allowed'], 403);
        }
        [$session, $token] = FieldSession::start($instructor, $key, $request->ip());
        AuditEntry::record('instructor_signed_in', "instructor {$instructor->uid}", ['client' => $key->kind, 'client_key' => $key->prefix, 'session' => $session->prefix], $instructor->email);

        return response()->json(['format_version' => '1', 'session_token' => $token, 'expires_at' => $session->expires_at->toIso8601ZuluString(),
            'idle_minutes' => FieldSession::IDLE_MINUTES] + $this->who($instructor, $key), 201);
    }

    public function destroy(Request $request)
    {
        /** @var FieldSession $session */
        $session = $request->attributes->get('field_session');
        $session->forceFill(['ended_at' => now()])->save();
        AuditEntry::record('instructor_signed_out', "instructor {$session->instructor->uid}", ['session' => $session->prefix], $session->instructor->email);

        return response()->noContent();
    }

    public function me(Request $request)
    {
        /** @var FieldSession $session */
        $session = $request->attributes->get('field_session');

        return response()->json(['format_version' => '1', 'expires_at' => $session->expires_at->toIso8601ZuluString(), 'idle_minutes' => FieldSession::IDLE_MINUTES]
            + $this->who($session->instructor, $request->attributes->get('field_client_key')));
    }

    private function who(Instructor $i, FieldClientKey $key): array
    {
        return [
            'instructor' => ['id' => $i->uid, 'name' => $i->name, 'licence_no' => $i->licence_no, 'type' => $i->type],
            'client' => ['kind' => $key->kind, 'offline_packages' => $key->offlinePackages() && ! $i->isExternal()],
        ];
    }
}
