<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FieldOfferStudent extends Model
{
    public $timestamps = false;

    protected $guarded = ['id'];

    public function offer()
    {
        return $this->belongsTo(FieldOffer::class, 'field_offer_id');
    }

    public function enrollment()
    {
        return $this->belongsTo(PracticalEnrollment::class, 'practical_enrollment_id');
    }
}
