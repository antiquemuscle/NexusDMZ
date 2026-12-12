<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** On the Sun: a file fetched from an instructor DMZ (intent/32 decision 121: student documents are kept at the Sun). */
class PracticalFile extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['fetched_at' => 'datetime'];
    }

    public function up()
    {
        return $this->belongsTo(PracticalUp::class, 'practical_up_id');
    }
}
