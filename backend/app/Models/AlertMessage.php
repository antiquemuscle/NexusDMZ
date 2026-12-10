<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class AlertMessage extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['emailed_to' => 'array', 'at' => 'datetime', 'handed_up_at' => 'datetime'];
    }

    /** Every message has an ID, so one handed up by a satellite is kept once at the Sun. */
    protected static function booted(): void
    {
        static::creating(function (AlertMessage $m) {
            $m->uid ??= 'alm_'.Str::lower((string) Str::ulid());
        });
    }

    public function alert()
    {
        return $this->belongsTo(Alert::class);
    }
}
