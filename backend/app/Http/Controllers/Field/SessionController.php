<?php

namespace App\Http\Controllers\Field;

use App\Models\AuditEntry;
use App\Models\FieldClientKey;
use App\Models\FieldSession;
use App\Models\Instructor;
use App\Models\ProvisioningKey;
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

    /**
     * User 2026-12-29: the Kiosk dashboard in the governance suite is the only
     * place instructors sign in. Having signed them in, the suite asks for
     * their field session here with its client key and, in
     * X-Provisioning-Key, its provisioning key. The instructor is named by
     * the suite's id (the ref it provisioned them with); they need no
     * password or authenticator on the DMZ.
     */
    public function delegated(Request $request)
    {
        $data = $request->validate(['instructor_ref' => ['required', 'string', 'max:80']]);
        /** @var FieldClientKey $key */
        $key = $request->attributes->get('field_client_key');
        $pv = ProvisioningKey::findLive((string) $request->header('X-Provisioning-Key'));
        if (! $pv) {
            return response()->json(['format_version' => '1', 'error' => 'unauthenticated'], 401);
        }
        $pv->forceFill(['last_used_at' => now()])->saveQuietly();
        $instructor = Instructor::where('external_ref', $data['instructor_ref'])->first();
        if (! $instructor || ! $instructor->isActive()) {
            AuditEntry::record('instructor_sign_in_refused', $instructor ? "instructor {$instructor->uid}" : 'unknown instructor',
                ['reason' => $instructor ? 'suspended' : 'unknown_ref', 'client_key' => $key->prefix, 'provisioning_key' => $pv->prefix], 'kiosk dashboard');

            return response()->json(['format_version' => '1', 'error' => $instructor ? 'suspended' : 'unknown_instructor'], $instructor ? 403 : 404);
        }
        if ($instructor->isExternal() && in_array($key->kind, FieldClientKey::INTERNAL_ONLY, true)) {
            AuditEntry::record('instructor_sign_in_refused', "instructor {$instructor->uid}", ['reason' => 'client_not_allowed', 'client' => $key->kind], 'kiosk dashboard');

            return response()->json(['format_version' => '1', 'error' => 'client_not_allowed'], 403);
        }
        [$session, $token] = FieldSession::start($instructor, $key, $request->ip());
        $instructor->forceFill(['last_signed_in_at' => now()])->saveQuietly();
        AuditEntry::record('instructor_signed_in', "instructor {$instructor->uid}", ['client' => $key->kind, 'client_key' => $key->prefix, 'session' => $session->prefix,
            'via' => 'kiosk dashboard', 'provisioning_key' => $pv->prefix], 'kiosk dashboard');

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
            'instructor' => ['id' => $i->uid, 'name' => $i->name, 'licence_no' => $i->licence_no, 'ltc_licence_no' => $i->ltc_licence_no, 'type' => $i->type],
            'client' => ['kind' => $key->kind, 'offline_packages' => $key->offlinePackages() && ! $i->isExternal()],
        ];
    }
}
