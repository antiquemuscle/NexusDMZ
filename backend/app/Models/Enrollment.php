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
        return ['enrolled_at' => 'datetime', 'expires_at' => 'datetime', 'status_at' => 'datetime', 'shared' => 'boolean', 'shared_at' => 'datetime', 'progress_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        // Round 8 (intent/32 decision 116): the EAN's first 3 letters are the company code.
        static::saving(function (Enrollment $e) {
            if ($e->isDirty('ean') || $e->company_code === null) {
                $e->company_code = CompanyCode::fromEan($e->ean) ?? $e->company_code;
            }
        });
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
