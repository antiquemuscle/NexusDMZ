<?php

namespace App\Http\Controllers\Intake;

use App\Services\Relay\SatelliteIntake;
use Illuminate\Http\Request;

/** POST /v1/sun/batch: a satellite receives what its Sun pushes (App\Services\Relay). */
class SunController
{
    public function batch(Request $request, SatelliteIntake $intake)
    {
        $data = $request->validate([
            'format_version' => ['required', 'in:1'],
            'items' => ['present', 'array', 'max:500'],
            'items.*.kind' => ['required', 'in:student,event,purge,question'],
            'items.*.dmz_id' => ['required_if:items.*.kind,student,purge', 'string', 'max:30'],
            'items.*.school' => ['required_if:items.*.kind,event,question', 'array'],
            'items.*.school.uid' => ['string', 'max:26'],
            'items.*.school.name' => ['string', 'max:255'],
            'items.*.first_name' => ['required_if:items.*.kind,student', 'string', 'max:255'],
            'items.*.last_name' => ['required_if:items.*.kind,student', 'string', 'max:255'],
            'items.*.logins' => ['array'],
            'items.*.logins.*.school.uid' => ['required', 'string', 'max:26'],
            'items.*.logins.*.school.name' => ['required', 'string', 'max:255'],
            'items.*.logins.*.lms_user_id' => ['required', 'integer'],
            'items.*.logins.*.match' => ['required', 'in:new,known'],
            'items.*.id' => ['required_if:items.*.kind,event', 'string', 'max:64'],
            'items.*.type' => ['required_if:items.*.kind,event', 'string', 'max:60'],
            'items.*.payload' => ['required_if:items.*.kind,event', 'array'],
            'items.*.serial' => ['required_if:items.*.kind,question', 'string', 'max:64'],
            'items.*.version' => ['required_if:items.*.kind,question', 'integer', 'min:1'],
            'items.*.content' => ['required_if:items.*.kind,question', 'array'],
        ]);

        return response()->json($intake->apply($request->input('items')));
    }
}
