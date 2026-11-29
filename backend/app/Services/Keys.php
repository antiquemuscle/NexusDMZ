<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\ConsoleKey;
use App\Models\School;
use App\Models\SchoolKey;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Str;

/**
 * School keys (intent/32 "Security"): a key id and a secret per school.
 * The secret is shown once, when issued, and stored encrypted (HMAC needs
 * it; it is never shown again). A school may hold two live keys, so a new
 * key can be put into NexusLMS before the old one is revoked.
 */
class Keys
{
    public const MAX_LIVE = 2;

    /** @return array{key: SchoolKey, secret: string} */
    public function issue(School $school, ?string $label = null): array
    {
        $live = $school->keys()->whereNull('revoked_at')->count();
        if ($live >= self::MAX_LIVE) {
            throw new \RuntimeException("{$school->name} already has ".self::MAX_LIVE.' live keys. Revoke one first.');
        }
        $secret = Str::random(48);
        $key = $school->keys()->create([
            'key_id' => 'sk_'.strtolower(Str::random(24)),
            'secret' => Crypt::encryptString($secret),
            'label' => $label,
        ]);
        AuditEntry::record('school_key_issued', "school {$school->uid}", ['key_id' => $key->key_id, 'label' => $label]);

        return ['key' => $key, 'secret' => $secret];
    }

    public function revoke(SchoolKey $key): void
    {
        if ($key->revoked_at) {
            return;
        }
        $key->update(['revoked_at' => now()]);
        AuditEntry::record('school_key_revoked', "school {$key->school->uid}", ['key_id' => $key->key_id]);
    }

    /** A console key (docs/api/console.md): the same rules, two live at once. @return array{key: ConsoleKey, secret: string} */
    public function issueConsole(Console $console, ?string $label = null): array
    {
        $live = $console->keys()->whereNull('revoked_at')->count();
        if ($live >= self::MAX_LIVE) {
            throw new \RuntimeException("{$console->name} already has ".self::MAX_LIVE.' live keys. Revoke one first.');
        }
        $secret = Str::random(48);
        $key = $console->keys()->create([
            'key_id' => 'ck_'.strtolower(Str::random(24)),
            'secret' => Crypt::encryptString($secret),
            'label' => $label,
        ]);
        AuditEntry::record('console_key_issued', "console {$console->name}", ['key_id' => $key->key_id, 'label' => $label]);

        return ['key' => $key, 'secret' => $secret];
    }

    public function revokeConsole(ConsoleKey $key): void
    {
        if ($key->revoked_at) {
            return;
        }
        $key->update(['revoked_at' => now()]);
        AuditEntry::record('console_key_revoked', "console {$key->console->name}", ['key_id' => $key->key_id]);
    }

    public function secret(SchoolKey|ConsoleKey $key): string
    {
        return Crypt::decryptString($key->secret);
    }
}
