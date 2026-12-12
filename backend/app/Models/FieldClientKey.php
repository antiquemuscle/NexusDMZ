<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A field app's Bearer key (instructor API section 2): one per kind of
 * device. The kind says what the device may keep: only AeA's own laptops
 * (aea_kiosk) may store packages offline. The token is shown once; only its
 * SHA-256 is kept.
 */
class FieldClientKey extends Model
{
    public const KINDS = [
        'aea_kiosk' => 'AeA laptop (Mode 2), offline packages allowed, internal instructors only',
        'web_portal' => 'Any browser (Modes 1 and 3), nothing stored',
        'phone' => 'Internal phone app (Mode 4), upload queue only, internal instructors only',
    ];

    /** Kinds an external instructor may not use (Hal Mode 3 and 4 rules). */
    public const INTERNAL_ONLY = ['aea_kiosk', 'phone'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function offlinePackages(): bool
    {
        return $this->kind === 'aea_kiosk';
    }

    /** @return array{0: self, 1: string} the key and its token (shown once) */
    public static function issue(string $kind, ?string $label = null): array
    {
        $prefix = 'fc_'.Str::lower(Str::random(10));
        $token = $prefix.'.'.Str::random(48);

        return [self::create(['kind' => $kind, 'prefix' => $prefix, 'hashed' => hash('sha256', $token), 'label' => $label]), $token];
    }

    public static function findLive(string $token): ?self
    {
        $key = self::where('hashed', hash('sha256', $token))->first();

        return $key && ! $key->revoked_at ? $key : null;
    }
}
