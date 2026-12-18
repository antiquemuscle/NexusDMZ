<?php

namespace App\Http\Controllers\Intake;

use App\Models\Hub;
use App\Models\Setting;
use App\Services\Enroll\EnrollmentIntake;
use App\Services\Field\FieldHubs;
use App\Services\Field\PracticalIntake;
use App\Services\Field\PracticalRules;
use App\Services\Field\Results;
use App\Services\Field\Upward;
use App\Services\Hubs;
use App\Services\Relay\Handup;
use App\Services\Relay\SatelliteIntake;
use App\Support\DmzKind;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

/** POST /v1/sun/batch: a satellite receives what its Sun pushes (App\Services\Relay). */
class SunController
{
    /** Instructor DMZ stage 6: the Sun fetches a file it was given notice of (intent/32 decision 122). */
    public function file(Upward $up, string $fileId)
    {
        $f = $up->file($fileId);
        abort_unless($f && Storage::disk(Results::DISK)->exists($f->path), 404);

        return response(Storage::disk(Results::DISK)->get($f->path), 200, ['Content-Type' => $f->content_type, 'X-Content-SHA256' => $f->sha256]);
    }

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
                // Stage 6: the Sun's acknowledgements and NexusLMS's answers ride down on the push.
                'acks' => ['array', 'max:500'],
                'acks.*.uid' => ['required', 'string', 'max:40'],
                'acks.*.files' => ['array'],
                'acks.*.files.*' => ['string', 'max:40'],
                'answers' => ['array', 'max:500'],
                'answers.*.result_id' => ['required', 'uuid'],
                'answers.*.status' => ['required', 'in:recorded,awaiting_approval,refused'],
                'answers.*.outcome' => ['nullable', 'in:passed,retest_needed,held'],
                'answers.*.recorded_at' => ['nullable', 'date'],
                'answers.*.certificate_issued' => ['boolean'],
                'answers.*.reason' => ['nullable', 'string', 'max:500'],
                // Round 10 (decision 133): the hubs, as they change.
                'hubs' => ['array', 'max:500'],
                'hubs.*.hub_id' => ['required', 'string', 'max:40'],
                'hubs.*.company_code' => ['required', 'string', 'max:10'],
                'hubs.*.name' => ['required', 'string', 'max:120'],
                'hubs.*.kind' => ['nullable', 'in:local,remote'],
                'hubs.*.address' => ['nullable', 'string', 'max:2000'],
                'hubs.*.town' => ['nullable', 'string', 'max:120'],
                'hubs.*.status' => ['required', 'in:active,removed'],
            ] + PracticalRules::enrollment('items.*.')
              // An enrollment whose student hasn't chosen yet comes with no preferences (found in the stage 6 test).
              + collect(PracticalRules::preferences('items.*.preferences.'))->except('items.*.preferences.lms_enrollment_id')
                  ->map(fn ($rules) => array_map(fn ($r) => $r === 'required' ? 'required_with:items.*.preferences' : $r, $rules))->all());
            $up = app(Upward::class);
            $hubs = FieldHubs::fromSun($data['hubs'] ?? []);
            $out = app(PracticalIntake::class)->apply($data['items']);
            $out['hubs'] = $hubs;
            $out['acked'] = $up->acks($data['acks'] ?? []);
            $out['answered'] = $up->answers($data['answers'] ?? []);

            // The answer hands up results and class notices (the instructor DMZ never calls the Sun).
            return response()->json(['format_version' => '1'] + $out + ['up' => $up->handup()]);
        }
        $data = $request->validate([
            'format_version' => ['required', 'in:1'],
            'items' => ['present', 'array', 'max:500'],
            // Round 5: invitation, group_link; round 6: company_link (found missing in the round 6 live test: one refused kind stopped every push).
            'items.*.kind' => ['required', 'in:student,event,purge,question,catalog,enrollment_update,report,invitation,group_link,company_link,level,practical_result,hub,certificate_file'],
            // 2026-12-13: practical results for consoles.
            'items.*.result_id' => ['required_if:items.*.kind,practical_result', 'uuid'],
            'items.*.lms_enrollment_id' => ['required_if:items.*.kind,practical_result', 'integer'],
            'items.*.grade' => ['required_if:items.*.kind,practical_result', 'string', 'max:16'],
            'items.*.files' => ['nullable', 'array'],
            'items.*.dmz_id' => ['required_if:items.*.kind,student,purge', 'string', 'max:30'],
            'items.*.school' => ['required_if:items.*.kind,event,question,catalog,group_link,practical_result,certificate_file', 'nullable', 'array'],
            // NexusLMS intent/37 R7: a certificate's redacted copy.
            'items.*.lms_certificate_id' => ['required_if:items.*.kind,certificate_file', 'integer'],
            'items.*.sha256' => ['required_if:items.*.kind,certificate_file', 'string', 'size:64'],
            'items.*.size' => ['required_if:items.*.kind,certificate_file', 'integer', 'min:1'],
            'items.*.data' => ['required_if:items.*.kind,catalog,invitation,company_link,level,hub', 'array'],
            'items.*.receipt' => ['required_if:items.*.kind,enrollment_update', 'string', 'max:40'],
            'items.*.status' => ['required_if:items.*.kind,enrollment_update,report', 'string', 'max:20'],
            'items.*.lines' => ['array'],
            'items.*.uid' => ['required_if:items.*.kind,report', 'string', 'max:30'],
            'meta' => ['nullable', 'array'],
            'meta.push_seconds' => ['nullable', 'integer', 'min:1'],
            'meta.schools' => ['nullable', 'array'],
            'meta.company_codes' => ['nullable', 'array'],
            'meta.company_codes.*' => ['string', 'max:10'],
            'items.*.school.uid' => ['string', 'max:26'],
            'items.*.school.name' => ['string', 'max:255'],
            'items.*.first_name' => ['required_if:items.*.kind,student', 'string', 'max:255'],
            'items.*.last_name' => ['required_if:items.*.kind,student', 'string', 'max:255'],
            'items.*.logins' => ['array'],
            'items.*.logins.*.school.uid' => ['required', 'string', 'max:26'],
            'items.*.logins.*.school.name' => ['required', 'string', 'max:255'],
            'items.*.logins.*.lms_user_id' => ['required', 'integer'],
            'items.*.logins.*.match' => ['required', 'in:new,known'],
            'items.*.logins.*.active' => ['sometimes', 'boolean'],
            'items.*.logins.*.status_at' => ['sometimes', 'nullable', 'date'],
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
            // Round 10: the codes the Sun designates this satellite to (its consoles keep those hub lists).
            if (array_key_exists('company_codes', $meta)) {
                $codes = is_array($meta['company_codes']) ? array_values(array_filter(array_map(fn ($c) => Hubs::code(is_string($c) ? $c : null), $meta['company_codes']), fn ($c) => $c && $c !== Hub::RETAIL)) : null;
                if ($codes !== Hubs::designation()) {
                    Setting::put(Hubs::DESIGNATION, $codes);
                }
            }
        }

        // The answer hands up what waits here for the Sun (round 3 stages 3, 7).
        return response()->json($intake->apply($request->input('items')) + $handup->answer());
    }
}
