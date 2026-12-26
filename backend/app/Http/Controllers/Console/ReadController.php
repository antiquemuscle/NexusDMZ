<?php

namespace App\Http\Controllers\Console;

use App\Models\AccessRule;
use App\Models\Person;
use App\Models\SchoolStudent;
use App\Services\ConsoleAccess;
use App\Services\Feed;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * The console read API's lists and lookups (docs/api/console.md). Every
 * answer is limited to what the console's scopes allow, narrowed by the
 * "as" user's access rule when one is named. Lists page by id: pass the
 * answer's "next" as "after" until it is null.
 */
class ReadController extends ConsoleController
{
    public function ping(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $console = $access->console;

        return $this->ok([
            'console' => $console->name,
            'manages_access' => $console->manages_access,
            // Round 10: whether this console may keep range hubs, and the codes this DMZ is designated to.
            'hubs' => (bool) $console->hubs,
            // Round 11: whether this console may revoke enrollments and switch students off and on.
            'students' => (bool) $console->students,
            'hub_lists' => HubController::where(),
            'scopes' => $access->scopes->load('school')->map(fn ($s) => [
                'school' => $s->school ? ['uid' => $s->school->uid, 'name' => $s->school->name] : null,
                'company_id' => $s->company_id,
                'see_questions' => $s->see_questions,
            ])->values()->all(),
            'as' => $access->rule ? self::rule($access->rule) : null,
        ]);
    }

    public function schools(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $ids = $access->scopes->contains(fn ($s) => $s->school_id === null) ? null : $access->scopes->pluck('school_id')->all();
        $schools = DB::table('schools')->when($ids !== null, fn ($q) => $q->whereIn('id', $ids))->orderBy('name')->get();

        return $this->ok(['data' => $schools->map(fn ($s) => ['uid' => $s->uid, 'name' => $s->name, 'status' => $s->status, 'last_event_at' => self::time($s->last_event_at)])->all()]);
    }

    public function companies(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $ids = $access->companyIds();
        $companies = DB::table('companies')->when($ids !== null, fn ($q) => $q->whereIn('company_id', $ids))->orderBy('name')->get();

        return $this->ok(['data' => $companies->map(fn ($c) => ['company_id' => $c->company_id, 'name' => $c->name])->all()]);
    }

    public function groups(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        // A group has no student, so only scopes that cover its company (or every company) show it.
        $q = DB::table('groups')->join('schools', 'schools.id', '=', 'groups.school_id')
            ->where('groups.id', '>', $after)->orderBy('groups.id')->limit($limit + 1)
            ->select('groups.*', 'schools.uid as school_uid');
        $access->records($q, 'groups.school_id', 'groups.company_id', 'NULL');

        return $this->list($q->get(), $limit, fn ($g) => [
            'school' => $g->school_uid,
            'lms_group_id' => (int) $g->lms_group_id,
            'name' => $g->name,
            'company_id' => $g->company_id,
            'company_source' => $g->company_source,
            'sharing' => $g->sharing,
            'status' => $g->status,
            'managers' => $g->managers === null ? null : (int) $g->managers,
            'members' => DB::table('group_memberships')->where('group_id', $g->id)->whereNull('left_at')->count(),
            // Round 5 (decision 93): seats per course as NexusLMS counts them.
            'seats' => DB::table('group_seats')->where('group_id', $g->id)->orderBy('lms_course_id')->get()->map(fn ($r) => [
                'lms_course_id' => (int) $r->lms_course_id, 'course_code' => $r->course_code, 'course_title' => $r->course_title,
                'total' => (int) $r->total, 'used' => (int) $r->used, 'remaining' => (int) $r->remaining,
                'owed' => (int) $r->owed, // round 6: seats owed for held enrollments
                // Issued from a console here, not yet applied by NexusLMS (counted nowhere until then).
                'pending' => DB::table('seats')->where('school_id', $g->school_id)->where('lms_group_id', $g->lms_group_id)
                    ->where('lms_course_id', $r->lms_course_id)->where('status', 'pending')->count(),
                'counted_at' => self::time($r->counted_at),
            ])->all(),
        ]);
    }

    public function students(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $q = DB::table('people')->where('people.id', '>', $after)->orderBy('people.id')->limit($limit + 1)->select('people.id')
            // Round 11: find a student by email, or by an EAN on one of their enrollments you may see.
            ->when($request->query('email'), fn ($q, $email) => $q->whereExists(fn ($c) => $c->selectRaw('1')->from('person_contacts')
                ->whereColumn('person_contacts.person_id', 'people.id')->where('person_contacts.kind', 'email')->where('person_contacts.value', mb_strtolower(trim((string) $email)))))
            ->when($request->query('ean'), fn ($q, $ean) => $q->whereIn('people.id', self::enrollmentQuery($access)
                ->where('enrollments.ean', trim((string) $ean))->select('enrollments.person_id')));
        $ids = $access->people($q)->pluck('id');
        $people = Person::with('contacts')->whereIn('id', $ids)->orderBy('id')->get();

        return $this->list($people, $limit, fn (Person $p) => ['dmz_student_id' => $p->dmz_id] + Feed::studentData($p) + ['updated_at' => self::time($p->updated_at)]);
    }

    /** One student: names, groups and enrollments (with their history), as far as this console may see. */
    public function student(Request $request, string $dmzId)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $id = $access->people(DB::table('people')->where('dmz_id', $dmzId)->select('people.id'))->value('id');
        if (! $id) {
            return $this->error('not_found', 404);
        }
        $person = Person::find($id);

        $groups = $access->records(
            DB::table('group_memberships')->join('groups', 'groups.id', '=', 'group_memberships.group_id')->join('schools', 'schools.id', '=', 'groups.school_id')
                ->where('group_memberships.person_id', $id)->orderBy('group_memberships.joined_at')
                ->select('groups.lms_group_id', 'groups.name', 'groups.company_id', 'schools.uid as school_uid', 'group_memberships.joined_at', 'group_memberships.left_at'),
            'group_memberships.school_id', 'groups.company_id', 'group_memberships.person_id',
        )->get();
        $enrollments = $this->enrollmentQuery($access)->where('enrollments.person_id', $id)->orderBy('enrollments.id')->get();
        $history = DB::table('enrollment_history')->whereIn('enrollment_id', $enrollments->pluck('id'))->orderBy('at')->orderBy('id')->get()->groupBy('enrollment_id');
        $certificates = self::certificates($enrollments);
        // Licenses (user, 2026-12-14): shown to the student's employers only when the student shared them.
        $licenses = $access->records(
            DB::table('licenses')->join('schools', 'schools.id', '=', 'licenses.school_id')->where('licenses.person_id', $id)->whereNull('licenses.removed_at')
                ->orderBy('licenses.id')->select('licenses.*', 'schools.uid as school_uid'),
            'licenses.school_id', 'licenses.company_id', 'licenses.person_id', 'licenses.shared',
        )->get();

        // Round 11: the student's logins at the schools in this console's scope, switched off or on.
        $everySchool = $access->scopes->contains(fn ($s) => $s->school_id === null);
        $logins = SchoolStudent::with('school')->where('person_id', $id)->orderBy('school_id')->get()
            ->filter(fn (SchoolStudent $l) => $everySchool || $access->scopes->contains(fn ($s) => (int) $s->school_id === (int) $l->school_id));

        return $this->ok([
            'data' => ['dmz_student_id' => $person->dmz_id] + Feed::studentData($person) + [
                'logins' => $logins->map(fn (SchoolStudent $l) => [
                    'school' => $l->school->uid, 'school_name' => $l->school->name, 'lms_user_id' => (int) $l->lms_user_id,
                    'active' => (bool) $l->active, 'status_at' => self::time($l->status_at),
                    'status_source' => $l->status_source, 'status_reason' => $l->status_reason, 'status_category' => $l->status_category,
                    // The profile check (2026-12-26): needs_correction holds certificate fields; flags only, never values.
                    'profile_qc_status' => $l->profile_qc_status, 'profile_qc_flags' => $l->profile_qc_flags ?? [],
                    'profile_qc_warnings' => $l->profile_qc_warnings ?? [], 'profile_qc_at' => self::time($l->profile_qc_at),
                ])->values()->all(),
                'groups' => $groups->map(fn ($g) => [
                    'school' => $g->school_uid, 'lms_group_id' => (int) $g->lms_group_id, 'name' => $g->name, 'company_id' => $g->company_id,
                    'joined_at' => self::time($g->joined_at), 'left_at' => self::time($g->left_at),
                ])->all(),
                'licenses' => $licenses->map(fn ($l) => [
                    'school' => $l->school_uid, 'lms_license_id' => (int) $l->lms_license_id, 'state' => $l->state, 'number' => $l->number,
                    'expires_on' => $l->expires_on, 'is_home' => (bool) $l->is_home, 'shared' => (bool) $l->shared,
                ])->values()->all(),
                'enrollments' => $enrollments->map(fn ($e) => self::enrollment($e, $certificates) + [
                    'history' => ($history[$e->id] ?? collect())->map(fn ($h) => ['status' => $h->status, 'final_score' => $h->final_score === null ? null : (float) $h->final_score, 'at' => self::time($h->at)])->values()->all(),
                ])->all(),
            ],
        ]);
    }

    public function enrollments(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $q = $this->enrollmentQuery($access)->where('enrollments.id', '>', $after)->orderBy('enrollments.id')->limit($limit + 1)
            // Round 8 (intent/32 decision 120): by company code, or by company (its own and its mapped codes).
            // Round 11 (decision 149): one student's enrollments.
            ->when($request->query('student'), fn ($q, $dmzId) => $q->where('people.dmz_id', (string) $dmzId))
            ->when($request->query('company_code'), fn ($q, $code) => $q->where('enrollments.company_code', strtoupper(trim((string) $code))))
            ->when($request->query('company'), fn ($q, $company) => $q->where(fn ($w) => $w->where('enrollments.company_id', $company)
                ->orWhereIn('enrollments.company_code', fn ($s) => $s->select('code')->from('company_codes')->where('company_id', $company))));

        $rows = $q->get();
        $certificates = self::certificates($rows);

        return $this->list($rows, $limit, fn ($e) => self::enrollment($e, $certificates));
    }

    public function answers(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $q = DB::table('answers')
            ->join('schools', 'schools.id', '=', 'answers.school_id')
            ->join('people', 'people.id', '=', 'answers.person_id')
            ->leftJoin('enrollments', fn ($j) => $j->on('enrollments.school_id', '=', 'answers.school_id')->on('enrollments.lms_enrollment_id', '=', 'answers.lms_enrollment_id'))
            ->where('answers.id', '>', $after)->orderBy('answers.id')->limit($limit + 1)
            ->select('answers.*', 'schools.uid as school_uid', 'people.dmz_id', 'enrollments.company_id');
        $access->records($q, 'answers.school_id', 'enrollments.company_id', 'answers.person_id', 'enrollments.shared', 'enrollments.company_code');

        return $this->list($q->get(), $limit, fn ($a) => [
            'id' => (int) $a->id,
            'school' => $a->school_uid,
            'dmz_student_id' => $a->dmz_id,
            'company_id' => $a->company_id,
            'lms_enrollment_id' => $a->lms_enrollment_id === null ? null : (int) $a->lms_enrollment_id,
            'serial' => $a->serial,
            'version' => (int) $a->version,
            'correct' => (bool) $a->correct,
            'seconds' => $a->seconds === null ? null : (int) $a->seconds,
            'kind' => $a->kind,
            'answered_at' => self::time($a->answered_at),
        ]);
    }

    /** Question content: only for consoles (and users) allowed to see it (decision 19). Every version, so any answer can be looked up. */
    public function questions(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $schools = $access->questionSchools();
        if ($schools === []) {
            return $this->error('questions_not_allowed', 403);
        }
        [$after, $limit] = $this->page($request);
        $q = DB::table('questions')->join('schools', 'schools.id', '=', 'questions.school_id')
            ->when($schools !== null, fn ($q) => $q->whereIn('questions.school_id', $schools))
            ->when($request->query('serial'), fn ($q, $serial) => $q->where('questions.serial', $serial))
            ->where('questions.id', '>', $after)->orderBy('questions.id')->limit($limit + 1)
            ->select('questions.*', 'schools.uid as school_uid');
        $rows = $q->get();
        $versions = DB::table('question_versions')->whereIn('question_id', $rows->take($limit)->pluck('id'))->orderBy('version')->get()->groupBy('question_id');

        return $this->list($rows, $limit, fn ($row) => [
            'school' => $row->school_uid,
            'serial' => $row->serial,
            'current_version' => (int) $row->current_version,
            'objective_code' => $row->objective_code,
            'concentration_code' => $row->concentration_code,
            'versions' => ($versions[$row->id] ?? collect())->map(fn ($v) => ['version' => (int) $v->version, 'content' => json_decode($v->content, true)])->values()->all(),
        ]);
    }

    public static function enrollmentQuery(ConsoleAccess $access): Builder
    {
        // The student's profile check at the enrollment's school (2026-12-26).
        $qc = fn (string $column) => DB::table('school_students')->whereColumn('school_students.person_id', 'enrollments.person_id')
            ->whereColumn('school_students.school_id', 'enrollments.school_id')->orderByDesc('school_students.id')->limit(1)->select($column);
        $q = DB::table('enrollments')->join('schools', 'schools.id', '=', 'enrollments.school_id')->join('people', 'people.id', '=', 'enrollments.person_id')
            ->select('enrollments.*', 'schools.uid as school_uid', 'schools.name as school_name', 'people.dmz_id')
            ->selectSub($qc('profile_qc_status'), 'profile_qc_status')->selectSub($qc('profile_qc_flags'), 'profile_qc_flags');

        return $access->records($q, 'enrollments.school_id', 'enrollments.company_id', 'enrollments.person_id', 'enrollments.shared', 'enrollments.company_code');
    }

    /** Certificates of these (already visible) enrollments, keyed "school:lms enrollment id" (user, 2026-12-14). */
    private static function certificates($enrollments): array
    {
        if ($enrollments->isEmpty()) {
            return [];
        }

        return DB::table('certificates')->join('schools', 'schools.id', '=', 'certificates.school_id')->select('certificates.*', 'schools.uid as school_uid')
            ->where(fn ($w) => $enrollments->each(fn ($e) => $w->orWhere(fn ($o) => $o->where('school_id', $e->school_id)->where('lms_enrollment_id', $e->lms_enrollment_id))))
            ->orderBy('id')->get()
            ->groupBy(fn ($c) => $c->school_id.':'.$c->lms_enrollment_id)
            ->map(fn ($g) => $g->map(fn ($c) => [
                'lms_certificate_id' => (int) $c->lms_certificate_id, 'number' => $c->number,
                'issued_at' => self::time($c->issued_at), 'expires_at' => self::time($c->expires_at), 'cancelled_at' => self::time($c->cancelled_at),
                // NexusLMS intent/37 R7 (2026-12-15): what it is, and its redacted copy when it has reached this DMZ.
                'version' => $c->version === null ? null : (int) $c->version,
                'certificate_name' => $c->certificate_name, 'course_code' => $c->course_code, 'completed_on' => $c->completed_on,
                'instructor' => $c->instructor ? json_decode($c->instructor, true) : null,
                'ean' => $c->ean,
                'redacted_copy' => $c->file_path ? [
                    'version' => (int) $c->file_version, 'sha256' => $c->redacted_sha256, 'size' => (int) $c->redacted_size,
                    'fields_redacted' => $c->fields_redacted ? json_decode($c->fields_redacted, true) : [],
                    'download' => '/v1/console/certificates/'.$c->school_uid.'/'.$c->lms_certificate_id.'/file',
                ] : null,
            ])->values()->all())->all();
    }

    private static function enrollment(object $e, array $certificates = []): array
    {
        return [
            'id' => (int) $e->id,
            'school' => $e->school_uid,
            'school_name' => $e->school_name ?? null,
            'lms_enrollment_id' => (int) $e->lms_enrollment_id,
            'dmz_student_id' => $e->dmz_id,
            'company_id' => $e->company_id,
            'company_code' => $e->company_code ?? null, // the EAN's first 3 letters (round 8)
            'mapped_company_id' => isset($e->company_code) ? self::codeCompany($e->company_code) : null,
            'ean' => $e->ean ?? null, // null = RETAIL (user, 2026-12-10)
            'retail' => ($e->ean ?? null) === null,
            // NexusLMS intent/34 stage 5: the student's consent (null = their school does not ask).
            'shared' => isset($e->shared) ? (bool) $e->shared : null,
            'course' => ['lms_course_id' => (int) $e->lms_course_id, 'code' => $e->course_code, 'title' => $e->course_title],
            'status' => $e->status,
            'final_score' => $e->final_score === null ? null : (float) $e->final_score,
            // How far the student is: the percentage NexusLMS shows them (user, 2026-12-20: by lesson
            // play time), else the course's top-level steps done of all of them (2026-12-19).
            'progress_pct' => self::percent($e),
            'steps_completed' => isset($e->steps_completed) ? (int) $e->steps_completed : null,
            'steps_total' => isset($e->steps_total) ? (int) $e->steps_total : null,
            'progress_at' => self::time($e->progress_at ?? null),
            'enrolled_at' => self::time($e->enrolled_at),
            'expires_at' => self::time($e->expires_at),
            'status_at' => self::time($e->status_at),
            'certificates' => $certificates[$e->school_id.':'.$e->lms_enrollment_id] ?? [],
            // The student's profile check (2026-12-26): needs_correction holds certificate fields.
            'profile_qc_status' => $e->profile_qc_status ?? null,
            'profile_qc_flags' => isset($e->profile_qc_flags) ? (json_decode($e->profile_qc_flags, true) ?? []) : [],
        ];
    }

    /**
     * 0-100: a completed course is 100; otherwise NexusLMS's percentage, or
     * steps done of all steps from an older NexusLMS; null until reported.
     */
    private static function percent(object $e): ?int
    {
        if ($e->status === 'completed') {
            return 100;
        }
        if (isset($e->progress_pct)) {
            return (int) $e->progress_pct;
        }
        if (! isset($e->steps_total, $e->steps_completed)) {
            return null;
        }

        return (int) $e->steps_total === 0 ? 0 : (int) min(100, floor(100 * (int) $e->steps_completed / (int) $e->steps_total));
    }

    /** The company a code is mapped to at the Sun (round 8), remembered for the request. */
    private static function codeCompany(string $code): ?string
    {
        return once(fn () => DB::table('company_codes')->pluck('company_id', 'code')->all())[$code] ?? null;
    }

    public static function rule(AccessRule $rule): array
    {
        return [
            'user' => $rule->user,
            'companies' => $rule->companies,
            // A level (one of the Sun's seven tiers) decides the switches below when set.
            'level' => $rule->level,
            'see_questions' => $rule->allows('console.questions'),
            'see_reports' => $rule->allows('console.reports'),
            'invitations' => $rule->allows('console.invitations'),
            'seats' => $rule->allows('console.seats'),
            'links' => $rule->allows('console.links'),
            'hubs' => $rule->allows('console.hubs'),
            'students' => $rule->allows('console.students'),
            'updated_by' => $rule->updated_by_user,
            'updated_at' => self::time($rule->updated_at),
        ];
    }
}
