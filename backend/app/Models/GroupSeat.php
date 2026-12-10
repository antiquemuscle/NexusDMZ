<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A NexusLMS group's seats for one course, as NexusLMS counts them (round 5, decision 93). */
class GroupSeat extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['counted_at' => 'datetime'];
    }
}
