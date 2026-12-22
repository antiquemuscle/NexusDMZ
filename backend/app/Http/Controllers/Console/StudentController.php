<?php

namespace App\Http\Controllers\Console;

use App\Models\EnrollmentRequest;
use App\Models\Person;
use App\Services\ConsoleAccess;
use App\Services\DuplicateResolutions;
use App\Services\StudentRequests;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Round 11 (NexusLMS intent/32 decisions 141-150): a console revokes a
 * student's enrollments and switches the student off or on, with a reason.
 * Needs a console the DMZ administrator allowed (dmz:console:students) and
 * a named user ("as") whose access rule allows students. Requests are read
 * back by their receipt.
 */
class StudentController extends ConsoleController
{
    private function writer(Request $request): ConsoleAccess|JsonResponse
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        if (! $access->console->students) {
            return $this->error('students_not_allowed', 403, ['message' => 'The DMZ administrator has not allowed this console to revoke or add enrollments or switch students.']);
        }
        if (! $access->rule) {
            return $this->error('as_required', 403, ['message' => 'Name the console user (as) whose access rule allows students.']);
        }
        if (! $access->rule->allows('console.students')) {
            return $this->error('students_not_allowed', 403, ['user' => $access->rule->user]);
        }

        return $access;
    }

    private function person(ConsoleAccess $access, string $dmzId): ?Person
    {
        $id = $access->people(DB::table('people')->where('dmz_id', $dmzId)->select('people.id'))->value('id');

        return $id ? Person::find($id) : null;
    }

    private function answer(array $result): JsonResponse
    {
        [$status, $body] = $result;

        return $status >= 400
            ? $this->error($body['error'], $status, array_diff_key($body, ['error' => 1]))
            : response()->json(['format_version' => self::FORMAT_VERSION, 'data' => $body], $status);
    }

    public function revoke(Request $request, string $dmzId, StudentRequests $requests)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'request_id' => ['required', 'string', 'min:6', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'reason' => ['required', 'string', 'max:2000'],
            'reason_category' => ['required', 'in:'.implode(',', StudentRequests::CATEGORIES)],
            // One way to name the courses: all of them, by enrollment id, or by course code (SKU).
            'all' => ['sometimes', 'boolean'],
            'enrollments' => ['sometimes', 'prohibits:course_codes', 'array', 'max:500'],
            'enrollments.*' => ['integer', 'min:1'],
            'course_codes' => ['sometimes', 'array', 'min:1', 'max:100'],
            'course_codes.*' => ['string', 'max:255'],
            'deactivate' => ['sometimes', 'boolean'],
        ]);
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        $body = $v->validated();
        if (empty($body['all']) && ! array_key_exists('enrollments', $body) && ! array_key_exists('course_codes', $body)) {
            return $this->error('invalid', 422, ['message' => 'Name the courses: "all": true, "enrollments" (ids, [] for none) or "course_codes".']);
        }
        if (trim($body['reason']) === '') {
            return $this->error('invalid', 422, ['message' => 'A reason is required, for the audit log.']);
        }
        $person = $this->person($access, $dmzId);
        if (! $person) {
            return $this->error('not_found', 404);
        }

        return $this->answer($requests->revoke($access, $person, $body));
    }

    /** POST /v1/console/students/{id}/enroll: a change order adds courses under the student's EAN. */
    public function enroll(Request $request, string $dmzId, StudentRequests $requests)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'request_id' => ['required', 'string', 'min:6', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'reason' => ['required', 'string', 'max:2000'],
            'reason_category' => ['required', 'in:'.implode(',', StudentRequests::CATEGORIES)],
            'ean' => ['required', 'string', 'max:64'],
            'course_codes' => ['required', 'array', 'min:1', 'max:100'],
            'course_codes.*' => ['string', 'max:255'],
        ]);
        if ($v->fails() || trim((string) $request->input('reason')) === '') {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray(), 'message' => 'A reason is required, for the audit log.']);
        }
        $person = $this->person($access, $dmzId);
        if (! $person) {
            return $this->error('not_found', 404);
        }

        return $this->answer($requests->enroll($access, $person, $v->validated()));
    }

    public function activate(Request $request, string $dmzId, StudentRequests $requests)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'request_id' => ['required', 'string', 'min:6', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'reason' => ['required', 'string', 'max:2000'],
            'reason_category' => ['required', 'in:'.implode(',', StudentRequests::CATEGORIES)],
        ]);
        if ($v->fails() || trim((string) $request->input('reason')) === '') {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray(), 'message' => 'A reason is required, for the audit log.']);
        }
        $person = $this->person($access, $dmzId);
        if (! $person) {
            return $this->error('not_found', 404);
        }

        return $this->answer($requests->activate($access, $person, $v->validated()));
    }

    /** GET /v1/console/student-requests/{receipt}: one of this console's requests, with each line's result. */
    public function show(Request $request, string $receipt)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $r = EnrollmentRequest::where('console_id', $access->console->id)->where('kind', StudentRequests::KIND)->where('receipt', $receipt)->first();

        return $r ? $this->ok(['data' => StudentRequests::data($r)]) : $this->error('not_found', 404);
    }

    /**
     * Duplicate resolution (2026-12-22): what would happen if {retire} were
     * retired in favour of {dmzId}. Changes nothing.
     */
    public function duplicatePreview(Request $request, string $dmzId, string $retireId, DuplicateResolutions $duplicates)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$keep, $retire] = [$this->person($access, $dmzId), $this->person($access, $retireId)];
        if (! $keep || ! $retire) {
            return $this->error('not_found', 404);
        }

        return $this->answer($duplicates->preview($access, $keep, $retire));
    }

    /** Carry out a previewed plan: one request, one receipt. */
    public function duplicateResolve(Request $request, string $dmzId, string $retireId, DuplicateResolutions $duplicates)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'request_id' => ['required', 'string', 'min:6', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'reason' => ['required', 'string', 'max:2000'],
            'reason_category' => ['required', 'in:'.implode(',', StudentRequests::CATEGORIES)],
            'investigation' => ['nullable', 'string', 'max:100'],
            'plan_hash' => ['required', 'string', 'size:64'],
        ]);
        if ($v->fails() || trim((string) $request->input('reason')) === '') {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray(), 'message' => 'A reason and the preview\'s plan_hash are required.']);
        }
        [$keep, $retire] = [$this->person($access, $dmzId), $this->person($access, $retireId)];
        if (! $keep || ! $retire) {
            return $this->error('not_found', 404);
        }

        return $this->answer($duplicates->resolve($access, $keep, $retire, $v->validated()));
    }

    /** Undo a resolution. Mode "reverse" today; others when the Command Center defines them. */
    public function duplicateRollback(Request $request, string $receipt, DuplicateResolutions $duplicates)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'request_id' => ['required', 'string', 'min:6', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'reason' => ['required', 'string', 'max:2000'],
            'reason_category' => ['required', 'in:'.implode(',', StudentRequests::CATEGORIES)],
            'mode' => ['required', 'in:'.implode(',', DuplicateResolutions::MODES)],
        ]);
        if ($v->fails() || trim((string) $request->input('reason')) === '') {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray(), 'message' => 'A reason and a rollback mode ('.implode(', ', DuplicateResolutions::MODES).') are required.']);
        }

        return $this->answer($duplicates->rollback($access, $receipt, $v->validated()));
    }
}
