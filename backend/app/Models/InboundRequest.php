<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** On the Sun: a request collected from a satellite (round 3 stage 3), split per school in the inbox. */
class InboundRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['refused' => 'array'];
    }

    public function satellite()
    {
        return $this->belongsTo(Satellite::class);
    }

    public function items()
    {
        return $this->hasMany(InboxItem::class);
    }
}
