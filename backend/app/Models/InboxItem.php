<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** On the Sun: one school's part of an inbound request, waiting for NexusLMS (round 3 stage 4). */
class InboxItem extends Model
{
    protected $table = 'inbox';

    protected $guarded = ['id'];

    protected $hidden = ['sensitive', 'released'];

    protected function casts(): array
    {
        return ['payload' => 'array', 'result' => 'array', 'fetched_at' => 'datetime', 'done_at' => 'datetime', 'released_at' => 'datetime'];
    }

    public function request()
    {
        return $this->belongsTo(InboundRequest::class, 'inbound_request_id');
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }

    /** Certificate fields NexusLMS released (2026-12-26), by line index, until they reach the console's DMZ or expire. */
    public function releasedValues(): array
    {
        return $this->released ? (array) json_decode(Crypt::decryptString($this->released), true) : [];
    }

    /** @return array<int|string, array<string, mixed>> */
    public function sensitiveValues(): array
    {
        return $this->sensitive ? (array) json_decode(Crypt::decryptString($this->sensitive), true) : [];
    }
}
