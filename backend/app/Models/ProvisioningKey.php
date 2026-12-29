<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * The governance suite's Bearer key for the provisioning API (user
 * 2026-12-29: instructor accounts come from its Kiosk dashboard). Server to
 * server only, never on a device. The token is shown once; only its SHA-256
 * is kept.
 */
class ProvisioningKey extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    /** @return array{0: self, 1: string} the key and its token (shown once) */
    public static function issue(?string $label = null): array
    {
        $prefix = 'pv_'.Str::lower(Str::random(10));
        $token = $prefix.'.'.Str::random(48);

        return [self::create(['prefix' => $prefix, 'hashed' => hash('sha256', $token), 'label' => $label]), $token];
    }

    public static function findLive(string $token): ?self
    {
        $key = self::where('hashed', hash('sha256', $token))->first();

        return $key && ! $key->revoked_at ? $key : null;
    }
}
