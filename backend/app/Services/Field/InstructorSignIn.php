<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\Instructor;
use App\Support\Totp;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Str;

/**
 * Email, password and authenticator code (instructor API 4.1), the same for
 * the field API and the instructor DMZ's own pages. A wrong email, password
 * or code all get the same answer; five wrong attempts lock the account.
 */
class InstructorSignIn
{
    /** @throws SignInRefused */
    public function attempt(string $email, string $password, string $code, string $via): Instructor
    {
        $instructor = Instructor::where('email', Str::lower(trim($email)))->first();
        if ($instructor?->isLocked()) {
            throw new SignInRefused('locked', 423, (int) now()->diffInSeconds($instructor->locked_until, true));
        }
        if ($instructor && $instructor->password) {
            $passwordOk = Hash::check($password, $instructor->password);
        } else {
            Hash::make($password); // about the same time as a real check, so a wrong email can't be told apart
            $passwordOk = false;
        }
        if (! $passwordOk) {
            $this->fail($instructor, $email, $via);
        }
        if (! $instructor->hasAuthenticator()) {
            throw new SignInRefused('authenticator_not_set_up', 403);
        }
        $step = Totp::verify($instructor->totp_secret, $code, $instructor->totp_last_step);
        if ($step === null) {
            $this->fail($instructor, $email, $via);
        }
        if (! $instructor->isActive()) {
            AuditEntry::record('instructor_sign_in_refused', "instructor {$instructor->uid}", ['reason' => 'suspended', 'via' => $via], 'sign-in');
            throw new SignInRefused('account_suspended', 403);
        }
        $instructor->forceFill(['failed_attempts' => 0, 'locked_until' => null, 'totp_last_step' => $step, 'last_signed_in_at' => now()])->save();

        return $instructor;
    }

    private function fail(?Instructor $instructor, string $email, string $via): never
    {
        $instructor?->registerFailure();
        AuditEntry::record('instructor_sign_in_failed', $instructor ? "instructor {$instructor->uid}" : null, ['email' => Str::lower(trim($email)), 'via' => $via], 'sign-in');

        throw new SignInRefused('invalid_credentials', 401);
    }
}
