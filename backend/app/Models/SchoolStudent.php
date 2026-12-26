<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class SchoolStudent extends Model
{
    protected $table = 'school_students';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['possible_duplicate_at' => 'datetime', 'active' => 'boolean', 'status_at' => 'datetime',
            'profile_qc_flags' => 'array', 'profile_qc_warnings' => 'array', 'profile_qc_at' => 'datetime'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }

    public function person(): BelongsTo
    {
        return $this->belongsTo(Person::class);
    }
}
