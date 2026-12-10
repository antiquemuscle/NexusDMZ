<?php

namespace App\Models;

// use Illuminate\Contracts\Auth\MustVerifyEmail;
use Database\Factories\UserFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Foundation\Auth\User as Authenticatable;
use Illuminate\Notifications\Notifiable;

#[Fillable(['name', 'email', 'password', 'role', 'level'])]
#[Hidden(['password', 'remember_token'])]
class User extends Authenticatable
{
    /** @use HasFactory<UserFactory> */
    use HasFactory, Notifiable;

    public const ROLES = ['manager', 'auditor'];

    /** A read-only admin: their level is read-only (Client Tier 2, auditors and regulators): sees its pages, changes nothing. */
    public function isAuditor(): bool
    {
        return (bool) $this->levelModel()?->read_only;
    }

    /** Their admin level (user, 2026-12-10): one of the seven tiers set on the Sun. */
    public function levelModel(): ?Level
    {
        return $this->levelCache ??= Level::byCode($this->level);
    }

    private ?Level $levelCache = null;

    /** An admin made with only the old role gets the matching level: manager = EXEC, auditor = C-L2. */
    protected static function booted(): void
    {
        static::creating(function (User $u) {
            $u->level ??= $u->role === 'auditor' ? 'C-L2' : 'EXEC';
        });
        static::saved(fn (User $u) => $u->levelCache = null);
    }

    /** Whether their level holds a task (Level::TASKS). An admin with no level holds none. */
    public function allows(string $task): bool
    {
        return (bool) $this->levelModel()?->allows($task);
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'email_verified_at' => 'datetime',
            'password' => 'hashed',
        ];
    }
}
