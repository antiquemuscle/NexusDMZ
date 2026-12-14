<?php

namespace App\Http\Controllers\Intake;

use App\Models\School;
use App\Services\Field\PracticalRules;
use App\Services\Field\PracticalStore;
use App\Services\Hubs;
use App\Services\Relay\PracticalRelay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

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

    /**
     * Round 10 (intent/32 decision 132): every company code's hub list and
     * the RETAIL list, for the "When and where" choice. With ?hash= the
     * hash NexusLMS last took, an unchanged answer is just that.
     */
    public function hubs(Request $request)
    {
        $lists = Hubs::lists();
        if ($request->query('hash') === $lists['hash']) {
            return response()->json(['format_version' => '1', 'hash' => $lists['hash'], 'unchanged' => true]);
        }

        return response()->json(['format_version' => '1', 'unchanged' => false] + $lists);
    }

    /** Stage 6: results and class notices waiting for this school (NexusLMS calls; the Sun never calls in). */
    public function inbox(Request $request, PracticalRelay $relay)
    {
        return response()->json(['format_version' => '1', 'items' => $relay->inbox($request->attributes->get('dmz_school'))]);
    }

    /** Stage 6: NexusLMS's answers; a result's answer goes back down to the instructor DMZ. */
    public function answers(Request $request, PracticalRelay $relay)
    {
        $data = $request->validate([
            'answers' => ['required', 'array', 'max:200'],
            'answers.*.uid' => ['required', 'string', 'max:40'],
            'answers.*.status' => ['required', 'in:received,recorded,awaiting_approval,refused'],
            'answers.*.outcome' => ['nullable', 'required_if:answers.*.status,recorded', 'in:passed,retest_needed,held'],
            'answers.*.recorded_at' => ['nullable', 'date'],
            'answers.*.certificate_issued' => ['boolean'],
            'answers.*.reason' => ['nullable', 'required_if:answers.*.status,refused', 'string', 'max:500'],
        ]);

        return response()->json(['format_version' => '1'] + $relay->answer($request->attributes->get('dmz_school'), $data['answers']));
    }

    /** Stage 6: a file named in a result, fetched by request (intent/32 decision 122). */
    public function file(Request $request, PracticalRelay $relay, string $fileId)
    {
        $f = $relay->fileFor($request->attributes->get('dmz_school'), $fileId);
        abort_unless($f && Storage::disk(PracticalRelay::DISK)->exists($f->path), 404);

        return response(Storage::disk(PracticalRelay::DISK)->get($f->path), 200, ['Content-Type' => $f->content_type, 'X-Content-SHA256' => $f->sha256]);
    }
}
