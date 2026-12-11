<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Enrollment extends Model
{
    protected $table = 'enrollments';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['enrolled_at' => 'datetime', 'expires_at' => 'datetime', 'status_at' => 'datetime', 'shared' => 'boolean', 'shared_at' => 'datetime'];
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
