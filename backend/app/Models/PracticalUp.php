<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** On the Sun: a result or class notice from an instructor DMZ, waiting for NexusLMS. */
class PracticalUp extends Model
{
    protected $table = 'practical_up';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'answer' => 'array', 'files_complete' => 'boolean', 'files_tried_at' => 'datetime',
            'acked_at' => 'datetime', 'delivered_at' => 'datetime', 'answered_at' => 'datetime', 'answer_sent_at' => 'datetime'];
    }

    public function files()
    {
        return $this->hasMany(PracticalFile::class);
    }
}
