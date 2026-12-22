<?php

namespace App\Services;

use App\Http\Controllers\Console\ReadController;
use App\Models\Enrollment;
use App\Models\EnrollmentRequest;
use App\Models\Person;
use App\Models\SchoolStudent;
use App\Services\Enroll\Catalogs;
use Illuminate\Support\Collection;

/**
 * Resolving a duplicate student (user, 2026-12-22; first real case:
 * AEA-AUD-INV-20261222-N1H0). One person was registered twice; the
 * Command Center picks the record to keep and the one to retire.
 *
 *  - preview: what would happen, from what this DMZ knows of both people's
 *    enrollments, with blockers and a plan_hash;
 *  - resolve: the same plan as one console request (one receipt). Courses
 *    the kept person lacks move to them under their original EAN, every
 *    course of the retired person is removed, their logins are switched off,
 *    and NexusLMS records the two as one person (duplicate_link), which the
 *    Sun and every satellite then show as merged_into;
 *  - rollback: undoes a resolution. Mode "reverse" is the first mode; other
 *    modes are left open for the Command Center to define (MODES).
 *
 * Nothing is moved that would lose a student's work: a course with progress
 * on the retired record blocks the plan (moving progress is not supported).
 */
class DuplicateResolutions
{
    /** Rollback modes. Others are added when the Command Center defines them. */
    public const MODES = ['reverse'];

    public function __construct(private StudentRequests $requests) {}

    /** @return array{0: int, 1: array} */
    public function preview(ConsoleAccess $access, Person $keep, Person $retire): array
    {
        if ($keep->id === $retire->id) {
            return [422, ['error' => 'same_person', 'message' => 'The record to keep and the record to retire are the same.']];
        }

        return [200, $this->plan($access, $keep, $retire)];
    }

    /** @return array{0: int, 1: array} */
    public function resolve(ConsoleAccess $access, Person $keep, Person $retire, array $body): array
    {
        if ($keep->id === $retire->id) {
            return [422, ['error' => 'same_person', 'message' => 'The record to keep and the record to retire are the same.']];
        }
        $plan = $this->plan($access, $keep, $retire);
        // The same request sent again answers its receipt, even after the plan has changed.
        if ($existing = EnrollmentRequest::where('console_id', $access->console->id)->where('idempotency_key', StudentRequests::KIND.':'.$body['request_id'])->first()) {
            return [202, StudentRequests::data($existing)];
        }
        if ($plan['merged_into'] !== null) {
            return [422, ['error' => 'already_merged', 'message' => 'The record to retire is already merged into '.$plan['merged_into'].'.', 'plan' => $plan]];
        }
        if (! hash_equals($plan['plan_hash'], (string) $body['plan_hash'])) {
            return [409, ['error' => 'plan_changed', 'message' => 'The students\' records changed since the preview. Review the new plan and send its plan_hash.', 'plan' => $plan]];
        }
        if ($plan['blockers'] !== []) {
            return [422, ['error' => 'blocked', 'message' => 'The plan has blockers; nothing was sent.', 'plan' => $plan]];
        }

        $resolution = array_filter([
            'keep' => $keep->dmz_id, 'retire' => $retire->dmz_id,
            'investigation' => isset($body['investigation']) ? mb_substr(trim((string) $body['investigation']), 0, 100) : null,
            'plan_hash' => $plan['plan_hash'],
        ], fn ($v) => $v !== null && $v !== '');
        $keptLogins = SchoolStudent::with('school')->where('person_id', $keep->id)->get()->keyBy('school_id');
        $retiredLogins = SchoolStudent::with('school')->where('person_id', $retire->id)->get()->keyBy('school_id');
        $email = $keep->contacts()->where('kind', 'email')->orderBy('id')->value('value');
        $lines = [];
        foreach ($plan['enrollments'] as $e) {
            if ($e['action'] !== 'move') {
                continue;
            }
            $login = $keptLogins->get($e['school_id']);
            $lines[] = array_filter([
                'school_id' => $e['school'], 'type' => 'enrollment_add', 'course_id' => $e['lms_course_id'], 'course_code' => $e['course_code'],
                'lms_user_id' => $login ? (int) $login->lms_user_id : null,
                'email' => $login ? null : $email, 'first_name' => $login ? null : $keep->first_name, 'last_name' => $login ? null : $keep->last_name,
                'ean' => $e['ean'], 'company_id' => $e['company_id'] ?? Catalogs::RETAIL,
                // The EAN is the retired record's: NexusLMS accepts it from that enrollment, and the kept student has it from now on.
                'ean_from_lms_enrollment_id' => $e['lms_enrollment_id'], 'from_dmz_student_id' => $retire->dmz_id,
            ], fn ($v) => $v !== null);
        }
        foreach ($plan['enrollments'] as $e) {
            $login = $retiredLogins->get($e['school_id']);
            $lines[] = [
                'school_id' => $e['school'], 'type' => 'enrollment_revoke', 'lms_enrollment_id' => $e['lms_enrollment_id'],
                'lms_user_id' => $login ? (int) $login->lms_user_id : null,
                'dmz_enrollment_id' => $e['id'], 'course_code' => $e['course_code'], 'company_id' => $e['company_id'] ?? Catalogs::RETAIL,
            ];
        }
        foreach ($plan['logins'] as $l) {
            if ($l['action'] === 'switch_off') {
                $lines[] = ['school_id' => $l['school'], 'type' => 'student_status', 'lms_user_id' => $l['lms_user_id'], 'active' => false];
            }
        }
        $first = collect($plan['logins'])->firstWhere('action', 'switch_off');
        if ($first) {
            $lines[] = ['school_id' => $first['school'], 'type' => 'duplicate_link', 'lms_user_id' => $first['lms_user_id'], 'merged_into' => $keep->dmz_id];
        }
        $lines = array_map(fn ($l) => $l + ['resolution' => $resolution], $lines);

        return $this->requests->send($access, $retire, $body, $lines, 'duplicate_resolution_sent');
    }

    /** @return array{0: int, 1: array} */
    public function rollback(ConsoleAccess $access, string $receipt, array $body): array
    {
        $original = EnrollmentRequest::where('console_id', $access->console->id)->where('receipt', $receipt)->first();
        $resolution = $original?->lines[0]['resolution'] ?? null;
        if (! $original || ! $resolution || isset($original->lines[0]['rollback_of'])) {
            return [404, ['error' => 'not_found', 'message' => 'No duplicate resolution with this receipt from this console.']];
        }
        if ($existing = EnrollmentRequest::where('console_id', $access->console->id)->where('idempotency_key', StudentRequests::KIND.':'.$body['request_id'])->first()) {
            return [202, StudentRequests::data($existing)];
        }
        if (EnrollmentRequest::where('console_id', $access->console->id)->where('lines->0->rollback_of', $receipt)->exists()) {
            return [409, ['error' => 'already_rolled_back', 'message' => 'This resolution was already rolled back.']];
        }
        if (! in_array($original->status, ['completed', 'partial'], true)) {
            return [409, ['error' => 'not_finished', 'message' => 'The resolution has not finished at NexusLMS yet; roll it back once it has.', 'status' => $original->status]];
        }
        $mode = $body['mode'];
        $results = collect($original->results ?? [])->keyBy('index');
        $lines = [];
        // "reverse": every step that took effect is undone, in the opposite order.
        foreach (array_reverse($original->lines) as $l) {
            $r = $results->get($l['index']) ?? [];
            $status = $r['status'] ?? null;
            $base = ['school_id' => $l['school_id'], 'course_code' => $l['course_code'] ?? null];
            $line = match (true) {
                $l['type'] === 'duplicate_link' && $status === 'linked' => $base + ['type' => 'duplicate_link', 'lms_user_id' => $l['lms_user_id'], 'merged_into' => $l['merged_into'], 'unlink' => true],
                $l['type'] === 'student_status' && $status === 'deactivated' => $base + ['type' => 'student_status', 'lms_user_id' => $l['lms_user_id'], 'active' => true],
                $l['type'] === 'enrollment_revoke' && $status === 'removed' => $base + ['type' => 'enrollment_restore', 'lms_enrollment_id' => $l['lms_enrollment_id'], 'lms_user_id' => $l['lms_user_id'] ?? null, 'dmz_enrollment_id' => $l['dmz_enrollment_id'] ?? null],
                $l['type'] === 'enrollment_add' && $status === 'enrolled' => $base + ['type' => 'enrollment_revoke', 'lms_enrollment_id' => (int) $r['lms_enrollment_id'], 'lms_user_id' => $r['lms_user_id'] ?? null, 'company_id' => $l['company_id'] ?? Catalogs::RETAIL],
                default => null,
            };
            if ($line) {
                $lines[] = array_filter($line, fn ($v) => $v !== null) + ['rollback_of' => $receipt, 'rollback_mode' => $mode, 'resolution' => $resolution];
            }
        }
        if ($lines === []) {
            return [422, ['error' => 'nothing_to_do', 'message' => 'Nothing in this resolution took effect, so there is nothing to undo.']];
        }
        $retire = Person::where('dmz_id', $resolution['retire'])->first();
        if (! $retire) {
            return [404, ['error' => 'not_found', 'message' => 'The retired record is no longer known here.']];
        }

        return $this->requests->send($access, $retire, $body, $lines, 'duplicate_rollback_sent');
    }

    /**
     * What a resolution would do, from this DMZ's records, within what this
     * console may see.
     */
    public function plan(ConsoleAccess $access, Person $keep, Person $retire): array
    {
        $open = fn (Person $p): Collection => ReadController::enrollmentQuery($access)->where('enrollments.person_id', $p->id)
            ->where('enrollments.status', '!=', 'cancelled')->orderBy('enrollments.id')->get();
        $kept = $open($keep);
        $retired = $open($retire);
        $blockers = [];
        $warnings = [];
        $steps = [];
        foreach ($retired as $e) {
            $code = mb_strtoupper((string) $e->course_code);
            $twin = $kept->first(fn ($k) => mb_strtoupper((string) $k->course_code) === $code && (int) $k->school_id === (int) $e->school_id);
            $progress = (int) ($e->progress_pct ?? 0) > 0 || (int) ($e->steps_completed ?? 0) > 0 || in_array($e->status, ['in_progress', 'completed'], true);
            $step = [
                'id' => (int) $e->id, 'lms_enrollment_id' => (int) $e->lms_enrollment_id, 'school' => $e->school_uid, 'school_id' => (int) $e->school_id,
                'school_name' => $e->school_name, 'lms_course_id' => (int) $e->lms_course_id, 'course_code' => $e->course_code, 'course_title' => $e->course_title,
                'ean' => $e->ean, 'company_id' => $e->company_id, 'status' => $e->status,
                'progress_pct' => $e->progress_pct === null ? null : (int) $e->progress_pct,
            ];
            $label = ($e->course_code ?: 'course').' (enrollment '.$e->id.')';
            if ($twin) {
                $step += ['action' => 'remove_duplicate', 'kept_enrollment_id' => (int) $twin->id];
                if ($progress) {
                    $blockers[] = ['code' => 'progress_on_duplicate', 'enrollment' => (int) $e->id, 'message' => "{$label} has progress on the record being retired; the kept record's run would replace it and the work would be lost."];
                }
            } else {
                $step['action'] = 'move';
                if (! filled($e->ean)) {
                    $blockers[] = ['code' => 'no_ean', 'enrollment' => (int) $e->id, 'message' => "{$label} was paid for by the student (no EAN); a change order can't move it."];
                }
                if ($progress) {
                    $blockers[] = ['code' => 'progress', 'enrollment' => (int) $e->id, 'message' => "{$label} has progress; moving starts a new run on the kept record and the work would be lost. Moving progress is not supported yet."];
                }
            }
            if ($e->status === 'completed') {
                $blockers[] = ['code' => 'completed', 'enrollment' => (int) $e->id, 'message' => "{$label} is completed; a completed course is not removed by a resolution."];
            }
            $steps[] = $step;
        }
        $hidden = Enrollment::where('person_id', $retire->id)->where('status', '!=', 'cancelled')->count() - $retired->count();
        if ($hidden > 0) {
            $warnings[] = ['code' => 'outside_view', 'message' => "The record being retired has {$hidden} open course(s) outside this console's view; they are not changed."];
        }
        $everySchool = $access->scopes->contains(fn ($s) => $s->school_id === null);
        $schools = $access->scopes->pluck('school_id')->filter()->map(fn ($id) => (int) $id)->all();
        $logins = [];
        foreach (SchoolStudent::with('school')->where('person_id', $retire->id)->orderBy('school_id')->get() as $login) {
            $inView = $everySchool || in_array((int) $login->school_id, $schools, true);
            $logins[] = [
                'school' => $login->school->uid, 'school_name' => $login->school->name, 'lms_user_id' => (int) $login->lms_user_id,
                'active' => $login->active === null ? null : (bool) $login->active,
                'action' => $inView ? 'switch_off' : 'outside_view',
            ];
            if (! $inView) {
                $warnings[] = ['code' => 'login_outside_view', 'message' => 'A login of the record being retired is at '.$login->school->name.', outside this console\'s view; it is not switched off.'];
            }
        }
        if (! collect($logins)->contains('action', 'switch_off')) {
            $blockers[] = ['code' => 'no_login', 'message' => 'The record being retired has no login at a school this console may see.'];
        }
        $hash = hash('sha256', json_encode([$keep->dmz_id, $retire->dmz_id, $steps, $logins, $kept->map(fn ($k) => [(int) $k->id, $k->status])->all()]));

        return [
            'keep' => ['dmz_student_id' => $keep->dmz_id, 'name' => $keep->name(), 'open_courses' => $kept->count()],
            'retire' => ['dmz_student_id' => $retire->dmz_id, 'name' => $retire->name(), 'open_courses' => $retired->count()],
            'merged_into' => $retire->merged_into,
            'enrollments' => $steps,
            'logins' => $logins,
            'blockers' => $blockers,
            'warnings' => $warnings,
            'plan_hash' => $hash,
        ];
    }
}
