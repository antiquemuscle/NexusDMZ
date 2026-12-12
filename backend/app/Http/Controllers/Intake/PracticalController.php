<?php

namespace App\Http\Controllers\Intake;

use App\Models\School;
use App\Services\Field\PracticalRules;
use App\Services\Field\PracticalStore;
use Illuminate\Http\Request;

/**
 * NexusLMS → Sun (intake API, instructor DMZ stage 2): practical enrollments
 * with their course bundles, and the student's preferred date and locations.
 * They are kept for the instructor DMZ only (intent/32 decision 125).
 */
class PracticalController
{
    public function enrollments(Request $request, PracticalStore $store)
    {
        $data = $request->validate(['format_version' => ['required', 'in:1'], 'enrollments' => ['required', 'array', 'max:100']] + PracticalRules::enrollment('enrollments.*.'));
        /** @var School $school */
        $school = $request->attributes->get('dmz_school');
        $results = [];
        foreach ($data['enrollments'] as $e) {
            try {
                $result = $store->putEnrollment($school->uid, $school->name, PracticalRules::cleanEnrollment($e), $e['updated_at'] ?? null);
            } catch (\InvalidArgumentException) {
                $result = 'code_in_use'; // another enrollment already has this code
            }
            $results[] = ['lms_enrollment_id' => (int) $e['lms_enrollment_id'], 'result' => $result];
        }

        return response()->json(['format_version' => '1', 'results' => $results]);
    }

    public function preferences(Request $request, PracticalStore $store)
    {
        $data = $request->validate(['format_version' => ['required', 'in:1'], 'preferences' => ['required', 'array', 'max:100']] + PracticalRules::preferences('preferences.*.'));
        $school = $request->attributes->get('dmz_school');
        $results = [];
        foreach ($data['preferences'] as $p) {
            $results[] = ['lms_enrollment_id' => (int) $p['lms_enrollment_id'], 'result' => $store->putPreferences($school->uid, (int) $p['lms_enrollment_id'], PracticalRules::cleanPreferences($p))];
        }

        return response()->json(['format_version' => '1', 'results' => $results]);
    }
}
