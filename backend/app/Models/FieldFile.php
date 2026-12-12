<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

/** An attachment to a result: first a notice, then the bytes when asked for (API 4.5-4.6). */
class FieldFile extends Model
{
    public const TYPES = ['application/pdf', 'image/jpeg', 'image/png'];

    public const MAX_BYTES = 20 * 1024 * 1024;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['received_at' => 'datetime'];
    }

    protected static function booted(): void
    {
        static::creating(fn (FieldFile $f) => $f->uid ??= 'fil_'.Str::lower((string) Str::ulid()));
    }

    public function result()
    {
        return $this->belongsTo(FieldResult::class, 'field_result_id');
    }
}
