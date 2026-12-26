<?php

namespace App\Services;

use App\Http\Controllers\Console\ReadController;
use App\Models\AuditEntry;
use App\Models\Catalog;
use App\Models\EnrollmentRequest;
use App\Models\Person;
use App\Models\SchoolStudent;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\SunInbox;
use App\Services\Relay\Handup;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Round 11 (NexusLMS intent/32 decisions 141-150, user 2026-12-17): a
 * console revokes a student's enrollments and switches the student off or
 * on, always with a reason. It travels like a seat revoke: handed up to
 * the Sun, collected by NexusLMS on its cycle, applied there, the results
 * back down; never calling NexusLMS or the Sun in reverse.
 *
 * Lines: enrollment_revoke (one per enrollment, to its school) and
 * student_status (one per login of the student at a school in the
 * console's scope). NexusLMS removes a course as its "Remove from this
 * course" does (no seat given back, decision 145), keeps a course the
 * student paid for as an objection (144), and switches the student at
 * every conjoined school as one (147).
 */
class StudentRequests
{
    public const KIND = 'students';

    public const LINE_TYPES = ['enrollment_revoke', 'enrollment_add', 'student_status', 'enrollment_restore', 'duplicate_link', 'certificate_upload', 'certificate_fields', 'profile_correction'];

    /** The console's removal reason categories (LEXaiNOVA SOP v1.0, user 2026-12-17). */
    public const CATEGORIES = ['group_leader_request', 'dropout_no_show', 'suspended_disciplinary', 'course_not_required', 'other'];

    public function __construct(private SunInbox $inbox) {}

    /**
     * POST /v1/console/students/{id}/revoke.
     *
     * @return array{0: int, 1: array}
     */
    public function revoke(ConsoleAccess $access, Person $person, array $body): array
    {
        $visible = ReadController::enrollmentQuery($access)->where('enrollments.person_id', $person->id)->orderBy('enrollments.id')->get()->keyBy('id');
        if (! empty($body['all'])) {
            $targets = $visible->filter(fn ($e) => $e->status !== 'cancelled')->values();
        } elseif (isset($body['course_codes'])) {
            // By course code (the console's SKU): every open enrollment of the student in that course.
            $codes = array_values(array_unique(array_map(fn ($c) => mb_strtoupper(trim((string) $c)), $body['course_codes'])));
            $open = $visible->filter(fn ($e) => $e->status !== 'cancelled');
            $unknown = array_values(array_filter($codes, fn ($c) => ! $open->contains(fn ($e) => mb_strtoupper((string) $e->course_code) === $c)));
            if ($unknown !== []) {
                return [422, ['error' => 'unknown_course', 'course_codes' => $unknown, 'message' => 'The student has no open enrollment you may see in these courses.']];
            }
            $targets = $open->filter(fn ($e) => in_array(mb_strtoupper((string) $e->course_code), $codes, true))->values();
        } else {
            $ids = array_values(array_unique(array_map('intval', $body['enrollments'] ?? [])));
            $unknown = array_values(array_diff($ids, $visible->keys()->map(fn ($k) => (int) $k)->all()));
            if ($unknown !== []) {
                return [422, ['error' => 'unknown_enrollment', 'enrollments' => $unknown, 'message' => 'These enrollments are not this student\'s, or are outside what this request may see.']];
            }
            $targets = collect($ids)->map(fn ($id) => $visible[$id])->values();
        }
        $logins = SchoolStudent::where('person_id', $person->id)->get();
        $lines = [];
        foreach ($targets as $e) {
            $lines[] = [
                'school_id' => $e->school_uid, 'type' => 'enrollment_revoke', 'lms_enrollment_id' => (int) $e->lms_enrollment_id,
                'lms_user_id' => ($l = $logins->firstWhere('school_id', $e->school_id)) ? (int) $l->lms_user_id : null,
                'dmz_enrollment_id' => (int) $e->id, 'course_code' => $e->course_code, 'company_id' => $e->company_id ?? Catalogs::RETAIL,
            ];
        }
        if (! empty($body['deactivate'])) {
            $lines = [...$lines, ...$this->statusLines($access, $logins, false)];
        }

        return $this->send($access, $person, $body, $lines, 'student_revoke_sent');
    }

    /**
     * POST /v1/console/students/{id}/enroll (user 2026-12-18): a change order
     * (CCO) adds courses by their exact NexusLMS course code, under an EAN
     * the student already has; a CCO changes an order, never opens one. The
     * code finds its school among the console's; NexusLMS applies each line
     * and answers enrolled or already_enrolled with warnings (never refusing
     * on enrollment rules), or refused (the EAN, a course closed to students).
     *
     * @return array{0: int, 1: array}
     */
    public function enroll(ConsoleAccess $access, Person $person, array $body): array
    {
        $ean = mb_strtoupper(trim((string) $body['ean']));
        $order = ReadController::enrollmentQuery($access)->where('enrollments.person_id', $person->id)
            ->whereRaw('upper(enrollments.ean) = ?', [$ean])->orderBy('enrollments.id')->first();
        if (! $order) {
            return [422, ['error' => 'unknown_ean', 'ean' => $body['ean'], 'message' => 'This EAN is not one of the student\'s that you may see. A change order changes an existing order; it never opens a new one.']];
        }
        $everySchool = $access->scopes->contains(fn ($sc) => $sc->school_id === null);
        $schools = $access->scopes->pluck('school_id')->filter()->map(fn ($id) => (int) $id)->all();
        $catalogs = Catalog::with('school')->get()->filter(fn ($c) => $c->school && ($everySchool || in_array((int) $c->school_id, $schools, true)));
        $logins = SchoolStudent::where('person_id', $person->id)->get();
        $email = $person->contacts()->where('kind', 'email')->orderBy('id')->value('value');
        $lines = [];
        $unknown = [];
        foreach (array_values(array_unique(array_map(fn ($c) => mb_strtoupper(trim((string) $c)), $body['course_codes']))) as $code) {
            $hits = [];
            foreach ($catalogs as $catalog) {
                foreach ($catalog->data['courses'] ?? [] as $course) {
                    if (mb_strtoupper((string) ($course['code'] ?? '')) === $code) {
                        $hits[] = [$catalog, $course];
                    }
                }
            }
            if (count($hits) !== 1) {
                $unknown[] = $code;

                continue;
            }
            [$catalog, $course] = $hits[0];
            $login = $logins->firstWhere('school_id', $catalog->school_id);
            $lines[] = array_filter([
                'school_id' => $catalog->school->uid, 'type' => 'enrollment_add', 'course_id' => (int) $course['id'], 'course_code' => $course['code'],
                'lms_user_id' => $login ? (int) $login->lms_user_id : null,
                // A school where the student has no login yet: NexusLMS makes one from these.
                'email' => $login ? null : $email, 'first_name' => $login ? null : $person->first_name, 'last_name' => $login ? null : $person->last_name,
                'ean' => $order->ean, 'company_id' => $order->company_id ?? Catalogs::RETAIL,
            ], fn ($v) => $v !== null);
        }
        if ($unknown !== []) {
            return [422, ['error' => 'unknown_course', 'course_codes' => $unknown, 'message' => 'No course with these codes at a school you may see (or the code is at more than one).']];
        }

        return $this->send($access, $person, $body + ['ean' => $order->ean], $lines, 'student_enroll_sent');
    }

    /**
     * POST /v1/console/students/{id}/activate.
     *
     * @return array{0: int, 1: array}
     */
    public function activate(ConsoleAccess $access, Person $person, array $body): array
    {
        $lines = $this->statusLines($access, SchoolStudent::where('person_id', $person->id)->get(), true);

        return $this->send($access, $person, $body, $lines, 'student_activate_sent');
    }

    /** One line per login of the student at a school in the console's scope. */
    private function statusLines(ConsoleAccess $access, $logins, bool $active): array
    {
        $everySchool = $access->scopes->contains(fn ($s) => $s->school_id === null);
        $schools = $access->scopes->pluck('school_id')->filter()->map(fn ($id) => (int) $id)->all();
        $lines = [];
        foreach ($logins->sortBy('school_id') as $login) {
            if (! $everySchool && ! in_array((int) $login->school_id, $schools, true)) {
                continue;
            }
            $lines[] = ['school_id' => $login->school->uid, 'type' => 'student_status', 'lms_user_id' => (int) $login->lms_user_id, 'active' => $active];
        }

        return $lines;
    }

    /**
     * Hand a request's lines to NexusLMS (also used by DuplicateResolutions).
     *
     * @return array{0: int, 1: array}
     */
    public function send(ConsoleAccess $access, Person $person, array $body, array $lines, string $audit, string $kind = self::KIND, array $sensitive = [], string $prefix = 'enr_'): array
    {
        if ($lines === []) {
            return [422, ['error' => 'nothing_to_do', 'message' => 'No enrollment to revoke and no login of this student at a school in this console\'s scope.']];
        }
        $by = $access->rule->user;
        $reason = mb_substr(trim((string) $body['reason']), 0, 2000);
        $category = $body['reason_category'];
        $lines = array_map(fn ($l, $i) => ['index' => $i] + $l + ['reason' => $reason, 'reason_category' => $category, 'by' => $by, 'console' => $access->console->name], $lines, array_keys($lines));
        $key = $kind.':'.$body['request_id'];
        $hash = hash('sha256', json_encode([$person->dmz_id, $audit, array_map(fn ($l) => array_diff_key($l, ['by' => 1, 'console' => 1]), $lines)]));
        if ($existing = EnrollmentRequest::where('console_id', $access->console->id)->where('idempotency_key', $key)->first()) {
            return $existing->body_hash === $hash
                ? [202, self::data($existing)]
                : [409, ['error' => 'idempotency_conflict', 'message' => 'This request_id was used before with different content.']];
        }
        $request = DB::transaction(function () use ($access, $person, $body, $lines, $key, $hash, $by, $reason, $audit, $kind, $sensitive, $prefix) {
            $request = EnrollmentRequest::create([
                'receipt' => $prefix.Str::lower((string) Str::ulid()), 'console_id' => $access->console->id, 'kind' => $kind,
                // A Command Center certificate's two PDFs (2026-12-23): encrypted, deleted once the Sun has them.
                'sensitive' => $sensitive === [] ? null : Crypt::encryptString(json_encode($sensitive)),
                'requested_by' => $by, 'idempotency_key' => $key, 'body_hash' => $hash, 'order_id' => (string) $body['request_id'],
                'source' => 'console', 'status' => 'received', 'lines' => $lines,
                'results' => array_map(fn ($l) => ['index' => $l['index'], 'status' => 'accepted'], $lines),
            ]);
            AuditEntry::record($audit, "student {$person->dmz_id}", [
                'reason' => $reason, 'reason_category' => $body['reason_category'], 'receipt' => $request->receipt, 'request_id' => (string) $body['request_id'],
                'enrollments' => array_values(array_filter(array_column($lines, 'lms_enrollment_id'))),
                'logins' => count(array_filter($lines, fn ($l) => $l['type'] === 'student_status')),
            ], "console {$access->console->name} for {$by}");

            return $request;
        });
        if (Seats::isSun()) { // written on the Sun itself: straight into its inbox for NexusLMS
            $this->inbox->collect(null, [Handup::request($request)]);
            $request->update(['collected_at' => now(), 'status' => 'collected', 'sensitive' => null]); // the inbox holds them now
        }

        return [202, self::data($request->fresh())];
    }

    /** A request as its console sees it: each line with NexusLMS's answer once it is back. */
    public static function data(EnrollmentRequest $r): array
    {
        $results = collect($r->results ?? [])->keyBy('index');

        return [
            'receipt' => $r->receipt, 'request_id' => $r->order_id, 'status' => $r->status, 'kind' => $r->kind,
            'reason' => $r->lines[0]['reason'] ?? null, 'reason_category' => $r->lines[0]['reason_category'] ?? null,
            'ean' => $r->lines[0]['ean'] ?? null,
            // A duplicate resolution (2026-12-22): the two people and the investigation; a rollback names the resolution it undoes.
            'resolution' => $r->lines[0]['resolution'] ?? null,
            'rollback_of' => $r->lines[0]['rollback_of'] ?? null,
            'rollback_mode' => $r->lines[0]['rollback_mode'] ?? null,
            'requested_by' => $r->requested_by, 'created_at' => $r->created_at?->toIso8601ZuluString(),
            'completed_at' => $r->completed_at?->toIso8601ZuluString(),
            'lines' => collect($r->lines ?? [])->map(fn ($l) => array_filter([
                'index' => $l['index'], 'type' => $l['type'] ?? null, 'school' => $l['school_id'] ?? null,
                'id' => $l['dmz_enrollment_id'] ?? null, 'lms_enrollment_id' => $l['lms_enrollment_id'] ?? null,
                'course_code' => $l['course_code'] ?? null, 'lms_user_id' => $l['lms_user_id'] ?? null,
                // A Command Center certificate (2026-12-23): what was sent, never the files.
                'issuance_serial' => $l['issuance_serial'] ?? null, 'supersedes' => $l['supersedes'] ?? null,
                'filename' => $l['filename'] ?? null, 'sha256' => $l['sha256'] ?? null, 'redacted_sha256' => $l['redacted_sha256'] ?? null,
                'active' => $l['active'] ?? null, 'unlink' => $l['unlink'] ?? null,
                // Certificate fields and profile corrections (2026-12-26): what was asked, never a value.
                'requested_fields' => $l['requested_fields'] ?? null, 'note' => $l['note'] ?? null,
            ], fn ($v) => $v !== null) + ['result' => array_diff_key($results->get($l['index']) ?? ['status' => 'accepted'], ['index' => 1])])->values()->all(),
        ];
    }
}
