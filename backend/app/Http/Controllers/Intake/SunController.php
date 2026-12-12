<?php

namespace App\Http\Controllers\Intake;

use App\Models\Setting;
use App\Services\Enroll\EnrollmentIntake;
use App\Services\Field\PracticalIntake;
use App\Services\Field\PracticalRules;
use App\Services\Relay\Handup;
use App\Services\Relay\SatelliteIntake;
use App\Support\DmzKind;
use Illuminate\Http\Request;

/** POST /v1/sun/batch: a satellite receives what its Sun pushes (App\Services\Relay). */
class SunController
{
    public function batch(Request $request, SatelliteIntake $intake, Handup $handup)
    {
        // The instructor DMZ receives practical enrollments only (intent/36 stage 2).
        if (DmzKind::isInstructor()) {
            $data = $request->validate([
                'format_version' => ['required', 'in:1'],
                'items' => ['present', 'array', 'max:500'],
                'items.*.kind' => ['required', 'in:practical_enrollment'],
                'items.*.seq' => ['required', 'integer', 'min:1'],
                'items.*.school.uid' => ['required', 'string', 'max:26'],
                'items.*.school.name' => ['required', 'string', 'max:255'],
                'items.*.lms_updated_at' => ['nullable', 'date'],
                'items.*.preferences' => ['nullable', 'array'],
            ] + PracticalRules::enrollment('items.*.')
              + collect(PracticalRules::preferences('items.*.preferences.'))->except('items.*.preferences.lms_enrollment_id')->all());

            return response()->json(['format_version' => '1'] + app(PracticalIntake::class)->apply($data['items']));
        }
        $data = $request->validate([
            'format_version' => ['required', 'in:1'],
            'items' => ['present', 'array', 'max:500'],
            // Round 5: invitation, group_link; round 6: company_link (found missing in the round 6 live test: one refused kind stopped every push).
            'items.*.kind' => ['required', 'in:student,event,purge,question,catalog,enrollment_update,report,invitation,group_link,company_link,level'],
            'items.*.dmz_id' => ['required_if:items.*.kind,student,purge', 'string', 'max:30'],
            'items.*.school' => ['required_if:items.*.kind,event,question,catalog,group_link', 'nullable', 'array'],
            'items.*.data' => ['required_if:items.*.kind,catalog,invitation,company_link,level', 'array'],
            'items.*.receipt' => ['required_if:items.*.kind,enrollment_update', 'string', 'max:40'],
            'items.*.status' => ['required_if:items.*.kind,enrollment_update,report', 'string', 'max:20'],
            'items.*.lines' => ['array'],
            'items.*.uid' => ['required_if:items.*.kind,report', 'string', 'max:30'],
            'meta' => ['nullable', 'array'],
            'meta.push_seconds' => ['nullable', 'integer', 'min:1'],
            'meta.schools' => ['nullable', 'array'],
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

        // The Sun tells its cycles, so platforms are told when to look again (decision 78).
        if ($meta = $request->input('meta')) {
            Setting::put(EnrollmentIntake::CYCLES, ['push_seconds' => (int) ($meta['push_seconds'] ?? 60), 'schools' => (array) ($meta['schools'] ?? [])]);
        }

        // The answer hands up what waits here for the Sun (round 3 stages 3, 7).
        return response()->json($intake->apply($request->input('items')) + $handup->answer());
    }
}
