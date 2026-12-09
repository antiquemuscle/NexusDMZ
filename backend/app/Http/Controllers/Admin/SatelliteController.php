<?php

namespace App\Http\Controllers\Admin;

use App\Models\Satellite;
use App\Models\School;
use App\Models\SunKey;
use App\Services\Relay\SunPush;

/**
 * Sun and satellites (intent/32 decisions 39-51), read-only for now: on a
 * Sun, the satellites it pushes to and how far each has got; on a
 * satellite, the keys its Sun signs with. Changes are made with the
 * dmz:satellite:* and dmz:sun:key:* commands.
 */
class SatelliteController
{
    public function index(SunPush $push)
    {
        $schools = School::pluck('name', 'uid');
        $satellites = Satellite::orderBy('name')->get()->map(fn (Satellite $s) => [
            'satellite' => $s,
            'backlog' => $push->backlog($s),
            'schools' => $s->school_uids === null ? 'Every school' : collect($s->school_uids)->map(fn ($u) => $schools[$u] ?? $u)->implode(', '),
        ]);
        $sunKeys = SunKey::orderByDesc('id')->get();
        $fromSun = School::where('via_sun', true)->count();

        return view('admin.satellites', compact('satellites', 'sunKeys', 'fromSun'));
    }
}
