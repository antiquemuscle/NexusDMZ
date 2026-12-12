<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** On the instructor DMZ: a result or class notice waiting to go up to the Sun (handed up on its pushes). */
class FieldOutbox extends Model
{
    protected $table = 'field_outbox';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'sent_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (FieldOutbox $o) => $o->uid ??= 'up_'.Str::lower((string) Str::ulid()));
    }

    public function enrollment()
    {
        return $this->belongsTo(PracticalEnrollment::class, 'practical_enrollment_id');
    }
}
