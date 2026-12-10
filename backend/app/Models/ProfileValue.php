<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** On the Sun: a student's profile value (round 3 stage 6); sensitive ones encrypted (decision 40). */
class ProfileValue extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['value'];

    protected function casts(): array
    {
        return ['sensitive' => 'boolean'];
    }
}
