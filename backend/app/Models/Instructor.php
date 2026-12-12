<?php

namespace App\Models;

use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Support\Str;

/**
 * A field instructor (intent/36; instructor API section 3): an independent
 * subcontractor or AeA's own instructor, belonging to no school. Accounts
 * are made by EXEC-OPS; the instructor chooses their password and sets up
 * an authenticator app from a one-use link. Nobody shares an account.
 */
class Instructor extends Authenticatable
{
    public const TYPES = ['internal', 'external'];

    /** Five wrong sign-ins lock the account for 15 minutes (API 4.1). */
    public const MAX_FAILURES = 5;

    public const LOCK_MINUTES = 15;

    public const SETUP_DAYS = 7;

    protected $guarded = ['id'];

    protected $hidden = ['password', 'totp_secret', 'setup_token_hash', 'remember_token'];

    protected function casts(): array
    {
        return [
            'password' => 'hashed',
            'totp_secret' => 'encrypted',
            'totp_confirmed_at' => 'datetime',
            'setup_token_expires_at' => 'datetime',
            'locked_until' => 'datetime',
            'last_signed_in_at' => 'datetime',
            'lookup_locked_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (Instructor $i) {
            $i->uid ??= 'ins_'.Str::lower((string) Str::ulid());
            $i->email = Str::lower(trim($i->email));
        });
    }

    public function isExternal(): bool
    {
        return $this->type === 'external';
    }

    public function isActive(): bool
    {
        return $this->status === 'active';
    }

    public function isLocked(): bool
    {
        return $this->locked_until !== null && $this->locked_until->isFuture();
    }

    public function hasAuthenticator(): bool
    {
        return $this->totp_confirmed_at !== null && $this->totp_secret;
    }

    public function registerFailure(): void
    {
        $failures = $this->failed_attempts + 1;
        $this->forceFill($failures >= self::MAX_FAILURES
            ? ['failed_attempts' => 0, 'locked_until' => now()->addMinutes(self::LOCK_MINUTES)]
            : ['failed_attempts' => $failures])->save();
        if ($failures >= self::MAX_FAILURES) {
            AuditEntry::record('instructor_locked', "instructor {$this->uid}", ['minutes' => self::LOCK_MINUTES], 'sign-in');
        }
    }

    /**
     * A new one-use setup link: the instructor chooses a password and sets up
     * their authenticator. Issuing one clears both, so it also serves as a
     * reset (a lost phone). The DMZ sends no email: the link is shown to the
     * administrator to pass on privately.
     */
    public function issueSetupLink(): string
    {
        $token = Str::random(48);
        $this->forceFill([
            'setup_token_hash' => hash('sha256', $token), 'setup_token_expires_at' => now()->addDays(self::SETUP_DAYS),
            'password' => null, 'totp_secret' => null, 'totp_confirmed_at' => null, 'totp_last_step' => null,
            'failed_attempts' => 0, 'locked_until' => null,
        ])->save();
        $this->sessions()->whereNull('ended_at')->update(['ended_at' => now()]);

        return rtrim((string) config('app.url'), '/').'/instructor/setup/'.$token;
    }

    public static function findBySetupToken(string $token): ?self
    {
        $i = self::where('setup_token_hash', hash('sha256', $token))->first();

        return $i && $i->setup_token_expires_at?->isFuture() ? $i : null;
    }

    public function locations()
    {
        return $this->belongsToMany(FieldLocation::class, 'instructor_locations');
    }

    public function sessions()
    {
        return $this->hasMany(FieldSession::class);
    }
}
