<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A school's catalog as NexusLMS sent it (round 3 stage 1): courses, packages, fields, groups. */
class Catalog extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'received_at' => 'datetime'];
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }
}
