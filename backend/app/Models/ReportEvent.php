<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One step in a report's audit trail: raised, viewed, noted, resolved (decision 73). */
class ReportEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['at' => 'datetime', 'sent_at' => 'datetime'];
    }

    public function report()
    {
        return $this->belongsTo(Report::class);
    }
}
