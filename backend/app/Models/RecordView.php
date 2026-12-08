<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Someone opened a student's record in the admin pages. */
class RecordView extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['viewed_at' => 'datetime'];
    }

    public static function note(string $dmzId): void
    {
        $user = auth()->user();
        self::create(['user_id' => $user?->id, 'actor' => $user?->email ?? 'unknown', 'dmz_id' => $dmzId, 'ip' => request()->ip(), 'viewed_at' => now()]);
    }
}
