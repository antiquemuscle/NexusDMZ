<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/**
 * An instructor signed in on a field app (API 4.1): lasts 12 hours and ends
 * after 15 minutes without a call. Only the token's SHA-256 is kept.
 */
class FieldSession extends Model
{
    public const HOURS = 12;

    public const IDLE_MINUTES = 15;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_seen_at' => 'datetime', 'ended_at' => 'datetime'];
    }

    public function instructor()
    {
        return $this->belongsTo(Instructor::class);
    }

    public function clientKey()
    {
        return $this->belongsTo(FieldClientKey::class, 'field_client_key_id');
    }

    /** @return array{0: self, 1: string} the session and its token (given once) */
    public static function start(Instructor $instructor, FieldClientKey $key, ?string $ip): array
    {
        $prefix = 'fs_'.Str::lower(Str::random(10));
        $token = $prefix.'.'.Str::random(48);

        return [self::create([
            'instructor_id' => $instructor->id, 'field_client_key_id' => $key->id, 'prefix' => $prefix, 'hashed' => hash('sha256', $token),
            'expires_at' => now()->addHours(self::HOURS), 'last_seen_at' => now(), 'ip' => $ip,
        ]), $token];
    }

    /** A live session for this token on this client key, or null (ended, expired or idle). */
    public static function findLive(string $token, FieldClientKey $key): ?self
    {
        $s = self::with('instructor')->where('hashed', hash('sha256', $token))->first();
        if (! $s || $s->ended_at || $s->field_client_key_id !== $key->id) {
            return null;
        }
        if ($s->expires_at->isPast() || $s->last_seen_at->lt(now()->subMinutes(self::IDLE_MINUTES))) {
            $s->forceFill(['ended_at' => now()])->save();

            return null;
        }

        return $s->instructor->isActive() ? $s : null;
    }
}
