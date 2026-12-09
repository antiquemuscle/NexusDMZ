<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** On a satellite DMZ: the key its Sun signs pushes with. */
class SunKey extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected function casts(): array
    {
        return ['last_used_at' => 'datetime', 'revoked_at' => 'datetime'];
    }
}
