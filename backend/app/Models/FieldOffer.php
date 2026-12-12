<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** A proposed class (dispatch): offered to the instructors at its location; the first to claim it gets it. */
class FieldOffer extends Model
{
    public const FITS = [
        'EXACT_DATE_LOC1' => 'Their date, their first-choice location',
        'EXACT_DATE_BACKUP_LOC' => 'Their date, one of their other locations',
        'BEST_FIT_DATE_CONSOLIDATED' => 'Their date, a location they didn’t choose',
    ];

    protected $guarded = ['id'];

    protected $attributes = ['status' => 'proposed'];

    protected function casts(): array
    {
        return ['session_date' => 'date', 'claimed_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (FieldOffer $o) => $o->uid ??= 'off_'.Str::lower((string) Str::ulid()));
    }

    public function location()
    {
        return $this->belongsTo(FieldLocation::class, 'field_location_id');
    }

    public function students()
    {
        return $this->hasMany(FieldOfferStudent::class);
    }

    public function instructor()
    {
        return $this->belongsTo(Instructor::class);
    }

    public function fieldClass()
    {
        return $this->belongsTo(FieldClass::class);
    }
}
