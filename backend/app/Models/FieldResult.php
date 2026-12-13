<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One result sent by a field app (API 4.5): the device's result_id is its uid. */
class FieldResult extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'received', 'safety_dismissal' => false, 'certificate_issued' => false];

    protected function casts(): array
    {
        return ['values' => 'array', 'items_missing' => 'array', 'mismatches' => 'array', 'safety_dismissal' => 'boolean',
            'certificate_issued' => 'boolean', 'assessed_at' => 'datetime', 'recorded_at' => 'datetime', 'activity' => 'array'];
    }

    public function claim()
    {
        return $this->belongsTo(FieldClaim::class, 'field_claim_id');
    }

    public function files()
    {
        return $this->hasMany(FieldFile::class);
    }
}
