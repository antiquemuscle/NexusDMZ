<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A notice waiting to go up to the Sun and NexusLMS (delivered in stage 6). */
class FieldOutbox extends Model
{
    protected $table = 'field_outbox';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'sent_at' => 'datetime'];
    }
}
