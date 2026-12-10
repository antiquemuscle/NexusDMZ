<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * A NexusLMS seat by its permanent ID (round 6, decisions 82, 87): as
 * NexusLMS last reported it, or issued from a console here and on its way
 * to NexusLMS (pending).
 */
class Seat extends Model
{
    protected $guarded = ['id'];

    public const PENDING = 'pending';

    protected function casts(): array
    {
        return ['used_at' => 'datetime', 'revoked_at' => 'datetime', 'issued_at' => 'datetime', 'changed_at' => 'datetime'];
    }

    protected $dateFormat = 'Y-m-d H:i:s.u';

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
