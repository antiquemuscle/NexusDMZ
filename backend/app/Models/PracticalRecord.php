<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** On a cluster satellite: a practical result from the Sun, for consoles (user, 2026-12-13). */
class PracticalRecord extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['data' => 'array', 'safety_dismissal' => 'boolean', 'assessed_at' => 'datetime'];
    }

    public function files()
    {
        return $this->hasMany(PracticalRecordFile::class);
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }
}
