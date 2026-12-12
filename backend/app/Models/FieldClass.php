<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A class claimed at once (API 4.3a, "session"): its claims expire together. */
class FieldClass extends Model
{
    public const MAX_STUDENTS = 40;

    public const DAYS_AFTER = 7;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['session_date' => 'date', 'expires_at' => 'datetime', 'released_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (FieldClass $c) => $c->uid ??= 'ses_'.Str::lower((string) Str::ulid()));
    }

    public function claims()
    {
        return $this->hasMany(FieldClaim::class);
    }
}
