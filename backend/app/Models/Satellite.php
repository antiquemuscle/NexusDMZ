<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** On a Sun DMZ: a satellite it pushes to (App\Services\Relay\SunPush). */
class Satellite extends Model
{
    protected $guarded = ['id'];

    protected $hidden = ['secret'];

    protected $attributes = ['feed_cursor' => 0, 'question_cursor' => 0, 'change_cursor' => 0, 'practical_cursor' => 0, 'hub_cursor' => 0, 'kind' => 'satellite', 'push_seconds' => 60, 'status' => 'active'];

    protected function casts(): array
    {
        return ['school_uids' => 'array', 'company_ids' => 'array', 'company_codes' => 'array', 'catalog_hashes' => 'array', 'last_push_at' => 'datetime', 'last_ok_at' => 'datetime',
            // Read as times by dmz:satellite:list, the admin Satellites page and the unreachable alert (fixed 2026-12-11).
            'heartbeat_at' => 'datetime', 'heartbeat_tried_at' => 'datetime'];
    }

    public function secretValue(): string
    {
        return Crypt::decryptString($this->secret);
    }

    /** The school ids this satellite receives, or null for every school. @return list<int>|null */
    public function schoolIds(): ?array
    {
        return $this->school_uids === null ? null : School::whereIn('uid', $this->school_uids)->pluck('id')->all();
    }
}
