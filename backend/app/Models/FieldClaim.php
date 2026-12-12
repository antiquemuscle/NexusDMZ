<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** One instructor's claim on one practical lesson of one enrollment (API 4.3). */
class FieldClaim extends Model
{
    public const DAYS = 7;

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'released_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (FieldClaim $c) => $c->uid ??= 'clm_'.Str::lower((string) Str::ulid()));
    }

    public function enrollment()
    {
        return $this->belongsTo(PracticalEnrollment::class, 'practical_enrollment_id');
    }

    public function instructor()
    {
        return $this->belongsTo(Instructor::class);
    }

    public function fieldClass()
    {
        return $this->belongsTo(FieldClass::class);
    }

    public function results()
    {
        return $this->hasMany(FieldResult::class);
    }

    /** Active and not past its expiry. */
    public function isLive(): bool
    {
        return $this->status === 'active' && $this->expires_at->isFuture();
    }

    public function scopeLive(Builder $q): void
    {
        $q->where('status', 'active')->where('expires_at', '>', now());
    }

    /** The lesson this claim is for, from the enrollment's bundle. */
    public function lesson(): ?array
    {
        return collect($this->enrollment->lessons)->firstWhere('lesson_id', $this->lesson_id);
    }
}
