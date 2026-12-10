<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** The reporting channel (round 3 stage 7, decisions 68-75): open until resolved with a reason. */
class Report extends Model
{
    public const KINDS = ['never_change_mismatch', 'refused_enrollment', 'possible_duplicate', 'skipped_value'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['details' => 'array', 'resolved_at' => 'datetime'];
    }

    public function events()
    {
        return $this->hasMany(ReportEvent::class)->orderBy('at')->orderBy('id');
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }
}
