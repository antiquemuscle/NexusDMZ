<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A file of a practical record on a cluster satellite (the TR-001 PDF, a target photo, a signed release). */
class PracticalRecordFile extends Model
{
    protected $guarded = ['id'];

    public function record()
    {
        return $this->belongsTo(PracticalRecord::class, 'practical_record_id');
    }
}
