<?php

namespace App\Http\Controllers\Intake;

use App\Models\ProfileValue;
use App\Models\SchoolStudent;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\SunInbox;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * Round 3 calls from a NexusLMS school to the Sun (signed with the school's
 * key, as the rest of intake): its catalog (stage 1), the enrollments
 * waiting for it and their results (stage 4), and students' profile values
 * (stage 6). NexusLMS always calls; the Sun never calls in (decision 52).
 */
class InboxController
{
    private function school(Request $request)
    {
        return $request->attributes->get('dmz_school');
    }

    public function catalog(Request $request, Catalogs $catalogs)
    {
        $request->validate([
            'catalog' => ['required', 'array'],
            'catalog.courses' => ['present', 'array'],
            'catalog.packages' => ['present', 'array'],
            'catalog.fields' => ['present', 'array'],
            'catalog.groups' => ['present', 'array'],
        ]);

        // Whole, not only the keys with rules: the catalog's lists carry more.
        return response()->json(['changed' => $catalogs->store($this->school($request), (array) $request->input('catalog'))]);
    }

    public function index(Request $request, SunInbox $inbox)
    {
        $cycle = $request->query('cycle_seconds');

        return response()->json(['format_version' => '1', 'items' => $inbox->waiting($this->school($request), ctype_digit((string) $cycle) ? (int) $cycle : null)]);
    }

    public function results(Request $request, SunInbox $inbox)
    {
        $request->validate([
            'results' => ['required', 'array', 'max:50'],
            'results.*.ref' => ['required', 'string', 'max:30'],
            'results.*.lines' => ['present', 'array'],
            'results.*.lines.*.index' => ['required', 'integer'],
            // Round 6: seat_revoked answers a console's revoke (found missing in the round 6 live test: one such line refused the school's whole results).
            // Round 11: a console's revoke (removed, already_removed, objection) and student switch (deactivated, activated, unchanged).
            // 2026-12-18: a change order's already_enrolled (missing until 2026-12-22: it would have refused the school's whole results).
            // 2026-12-22: duplicate resolution (restored, linked, unlinked).
            // 2026-12-23: a Command Center certificate (attached, already_attached).
            'results.*.lines.*.status' => ['required', 'in:enrolled,already_enrolled,seats_added,seat_revoked,extended,refused,removed,already_removed,objection,deactivated,activated,unchanged,restored,linked,unlinked,attached,already_attached'],
        ]);

        return response()->json($inbox->results($this->school($request), (array) $request->input('results')));
    }

    /** A student's profile values (stage 6): sensitive ones kept encrypted; an empty value removes it. */
    public function profile(Request $request)
    {
        $data = $request->validate([
            'lms_user_id' => ['required', 'integer'],
            'dmz_student_id' => ['nullable', 'string', 'max:30'],
            'values' => ['present', 'array', 'max:200'],
            'values.*.sensitive' => ['boolean'],
        ]);
        $school = $this->school($request);
        $dmzId = $data['dmz_student_id'] ?? SchoolStudent::join('people', 'people.id', '=', 'school_students.person_id')
            ->where('school_students.school_id', $school->id)->where('school_students.lms_user_id', $data['lms_user_id'])->value('people.dmz_id');
        DB::transaction(function () use ($data, $school, $dmzId) {
            foreach ((array) request()->input('values') as $key => $v) {
                $value = $v['value'] ?? null;
                $where = ['school_id' => $school->id, 'lms_user_id' => $data['lms_user_id'], 'key' => (string) $key];
                if ($value === null || $value === '' || $value === []) {
                    ProfileValue::where($where)->delete();

                    continue;
                }
                $sensitive = (bool) ($v['sensitive'] ?? false);
                $plain = is_string($value) ? $value : json_encode($value);
                ProfileValue::updateOrCreate($where, ['dmz_id' => $dmzId, 'sensitive' => $sensitive, 'value' => $sensitive ? Crypt::encryptString($plain) : $plain]);
            }
        });

        return response()->json(['ok' => true, 'saved' => count($data['values'])]);
    }
}
