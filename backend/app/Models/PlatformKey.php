<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * A platform's Bearer key (decision 67). The token is shown once; only its
 * SHA-256 is kept, with a short prefix to tell keys apart.
 */
class PlatformKey extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['revoked_at' => 'datetime', 'last_used_at' => 'datetime'];
    }

    public function platform()
    {
        return $this->belongsTo(Platform::class);
    }

    /** @return array{0: self, 1: string} the key and its token (shown once) */
    public static function issue(Platform $platform, ?string $label = null): array
    {
        $prefix = 'pk_'.Str::lower(Str::random(10));
        $token = $prefix.'.'.Str::random(48);

        return [self::create(['platform_id' => $platform->id, 'prefix' => $prefix, 'hashed' => hash('sha256', $token), 'label' => $label]), $token];
    }

    public static function findLive(string $token): ?self
    {
        $key = self::with('platform')->where('hashed', hash('sha256', $token))->first();

        return $key && ! $key->revoked_at && $key->platform->status === 'active' ? $key : null;
    }
}
