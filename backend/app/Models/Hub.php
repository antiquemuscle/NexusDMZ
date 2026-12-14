<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A range hub a company approved (intent/32 round 10, decisions 126-140):
 * on its company code's list. RETAIL is the Sun's default list.
 */
class Hub extends Model
{
    public const RETAIL = 'RETAIL';

    public const KINDS = ['local', 'remote'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['removed_at' => 'datetime', 'state_at' => 'datetime', 'pending_handup' => 'boolean'];
    }
}
