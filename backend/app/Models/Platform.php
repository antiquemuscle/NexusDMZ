<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** An enrollment platform on a satellite (round 3 stage 2): its keys enroll into its schools only (decision 66). */
class Platform extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['status' => 'active'];

    protected function casts(): array
    {
        return ['school_uids' => 'array'];
    }

    public function keys()
    {
        return $this->hasMany(PlatformKey::class);
    }

    /** @return list<int> */
    public function schoolIds(): array
    {
        return School::whereIn('uid', $this->school_uids ?? [])->pluck('id')->all();
    }
}
