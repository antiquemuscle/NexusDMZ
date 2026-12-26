<?php

namespace App\Services\Relay;

use App\Jobs\ProjectEvents;
use App\Models\Group;
use App\Models\GroupSeat;
use App\Models\Level;
use App\Models\OrderReview;
use App\Models\Person;
use App\Models\PersonContact;
use App\Models\Question;
use App\Models\QuestionVersion;
use App\Models\Report;
use App\Models\ReportEvent;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Services\CompanyLinks;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\Invitations;
use App\Services\Enroll\OrderReviews;
use App\Services\Enroll\RequestUpdate;
use App\Services\Feed;
use App\Services\Hubs;
use App\Services\Purge;
use App\Support\Normalize;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * On a satellite DMZ: applies a batch pushed by the Sun (SunPush). The Sun
 * has already matched people, so its DMZ student IDs are kept as they are.
 * Everything is idempotent: the same batch twice changes nothing. Events go
 * through the same projection as events from a school, so the satellite's
 * tables and console feed look exactly as if the schools had sent to it.
 */
class SatelliteIntake
{
    /** @var array<string, School> */
    private array $schools = [];

    public function __construct(private Feed $feed, private Purge $purge, private Catalogs $catalogs, private Invitations $invitations) {}

    /** @return array{applied: int, events: int} */
    public function apply(array $items): array
    {
        $project = [];
        $events = 0;
        DB::transaction(function () use ($items, &$project, &$events) {
            foreach ($items as $item) {
                match ($item['kind']) {
                    'student' => $this->student($item),
                    'purge' => $this->purgeStudent($item['dmz_id']),
                    'question' => $this->question($item),
                    'catalog' => $this->catalogs->store($this->school($item['school']), $item['data']),
                    'enrollment_update' => RequestUpdate::apply($item),
                    'company_link' => CompanyLinks::fromSun($item['data']),
                    'hub' => Hubs::fromSun($item['data']),
                    'level' => Level::fromSun($item['data']),
                    'report' => $this->report($item),
                    'invitation' => $this->invitations->fromSun($item['data']),
                    'group_link' => $this->groupLink($item),
                    'practical_result' => PracticalRecords::fromSun($item, $this->school($item['school'])),
                    'certificate_file' => CertificateFiles::fromSun($item, $this->school($item['school'])),
                    'event' => (function () use ($item, &$project, &$events) {
                        $school = $this->school($item['school']);
                        $events += DB::table('events')->insertOrIgnore([
                            'school_id' => $school->id,
                            'source_event_id' => $item['id'],
                            'type' => $item['type'],
                            'format_version' => $item['format_version'],
                            'dmz_id' => $item['payload']['dmz_student_id'] ?? null,
                            'occurred_at' => Carbon::parse($item['occurred_at'])->utc(),
                            'payload' => json_encode($item['payload']),
                            'created_at' => now(),
                            'updated_at' => now(),
                        ]);
                        $school->forceFill(['last_event_at' => now()])->saveQuietly();
                        $project[$school->id] = true;
                    })(),
                };
            }
        });
        foreach (array_keys($project) as $schoolId) {
            ProjectEvents::dispatch($schoolId);
        }

        return ['applied' => count($items), 'events' => $events];
    }

    /** A report as the Sun holds it, with its steps (stage 7). */
    private function report(array $item): void
    {
        $school = $item['school'] ? $this->school($item['school']) : null;
        $report = Report::updateOrCreate(['uid' => $item['uid']], [
            'kind' => $item['kind'], 'school_id' => $school?->id, 'dmz_id' => $item['dmz_student_id'] ?? null,
            'lms_user_id' => $item['lms_user_id'] ?? null, 'company_id' => $item['company_id'] ?? null,
            'summary' => $item['summary'], 'details' => $item['details'] ?? [], 'status' => $item['status'],
            'resolution' => $item['resolution'] ?? null, 'resolved_by' => $item['resolved_by'] ?? null,
            'resolved_at' => $item['resolved_at'] ?? null,
        ]);
        if ($report->wasRecentlyCreated && ! empty($item['raised_at'])) {
            $report->forceFill(['created_at' => Carbon::parse($item['raised_at'])])->saveQuietly();
        }
        foreach ($item['events'] ?? [] as $e) {
            $event = ReportEvent::firstOrCreate(['uid' => $e['uid']], [
                'report_id' => $report->id, 'action' => $e['action'], 'by' => $e['by'] ?? null,
                'note' => $e['note'] ?? null, 'at' => Carbon::parse($e['at']), 'sent_at' => now(),
            ]);
            if ($event->sent_at === null) {
                $event->update(['sent_at' => now()]); // our own step, seen back from the Sun
            }
        }
        // A review closed here before its report arrived resolves it now (user, 2026-12-19).
        if ($report->kind === 'refused_enrollment' && $report->status === 'open' && isset($report->details['receipt'])) {
            $review = OrderReview::whereHas('request', fn ($q) => $q->where('receipt', $report->details['receipt']))
                ->where('line_index', (int) ($report->details['index'] ?? -1))->whereIn('status', OrderReview::CLOSED)->first();
            if ($review) {
                app(OrderReviews::class)->resolveReport($review);
            }
        }
    }

    /** The Sun linked a NexusLMS group to a company (round 5, decision 94). */
    private function groupLink(array $item): void
    {
        $school = $this->school($item['school']);
        // The whole group comes along: a company satellite may never have had it before the link.
        $group = Group::updateOrCreate(['school_id' => $school->id, 'lms_group_id' => $item['lms_group_id']], [
            'name' => $item['name'] ?? 'Group '.$item['lms_group_id'], 'company_id' => $item['company_id'], 'company_source' => $item['company_source'] ?? 'dmz',
            'sharing' => $item['sharing'] ?? null, 'status' => $item['status'] ?? 'active', 'managers' => $item['managers'] ?? null,
        ]);
        foreach ($item['seats'] ?? [] as $seat) {
            GroupSeat::updateOrCreate(['group_id' => $group->id, 'lms_course_id' => $seat['lms_course_id']], [
                'school_id' => $school->id, 'course_code' => $seat['course_code'] ?? null, 'course_title' => $seat['course_title'] ?? null,
                'total' => $seat['total'], 'used' => $seat['used'], 'remaining' => $seat['remaining'], 'owed' => (int) ($seat['owed'] ?? 0),
                'counted_at' => isset($seat['counted_at']) ? Carbon::parse($seat['counted_at']) : null,
            ]);
        }
    }

    private function school(array $s): School
    {
        if (isset($this->schools[$s['uid']])) {
            return $this->schools[$s['uid']];
        }
        $school = School::firstOrCreate(['uid' => $s['uid']], ['name' => $s['name'], 'via_sun' => true]);
        if ($school->name !== $s['name']) {
            $school->update(['name' => $s['name']]);
        }

        return $this->schools[$s['uid']] = $school;
    }

    private function student(array $item): void
    {
        $person = Person::firstOrNew(['dmz_id' => $item['dmz_id']]);
        $before = $person->exists ? Feed::studentData($person) : null;
        $person->fill([
            'first_name' => $item['first_name'],
            'last_name' => $item['last_name'],
            'first_key' => Normalize::name($item['first_name']),
            'last_key' => Normalize::name($item['last_name']),
        ])->save();
        $contacts = array_merge(
            array_map(fn ($e) => ['email', Normalize::email($e)], $item['emails'] ?? []),
            array_map(fn ($p) => ['phone', Normalize::phone($p)], $item['phones'] ?? []),
        );
        foreach ($contacts as [$kind, $value]) {
            if ($value) {
                PersonContact::firstOrCreate(['person_id' => $person->id, 'kind' => $kind, 'value' => $value]);
            }
        }
        $newLogin = false;
        $firstSchool = null;
        foreach ($item['logins'] ?? [] as $login) {
            $school = $this->school($login['school']);
            $firstSchool ??= $school;
            $row = SchoolStudent::updateOrCreate(
                ['school_id' => $school->id, 'lms_user_id' => $login['lms_user_id']],
                ['person_id' => $person->id, 'match' => $login['match'], 'possible_duplicate_at' => $login['possible_duplicate_at'] ?? null],
            );
            // Round 11: the login's status, unless an event here already said something newer.
            $statusAt = isset($login['status_at']) ? Carbon::parse($login['status_at']) : null;
            if (array_key_exists('active', $login) && $statusAt && (! $row->status_at || $statusAt->gt($row->status_at))) {
                $row->update(['active' => (bool) $login['active'], 'status_at' => $statusAt]);
            }
            // The profile check (2026-12-26), as the Sun holds it.
            if (array_key_exists('profile_qc_status', $login)) {
                $row->update([
                    'profile_qc_status' => $login['profile_qc_status'], 'profile_qc_flags' => $login['profile_qc_flags'] ?? null,
                    'profile_qc_warnings' => $login['profile_qc_warnings'] ?? null,
                    'profile_qc_at' => isset($login['profile_qc_at']) ? Carbon::parse($login['profile_qc_at']) : null,
                ]);
            }
            $newLogin = $newLogin || $row->wasRecentlyCreated;
        }
        if ($firstSchool && ($newLogin || Feed::studentData($person) !== $before)) {
            $this->feed->student($person, $firstSchool->id);
        }
    }

    private function purgeStudent(string $dmzId): void
    {
        if (Person::where('dmz_id', $dmzId)->exists()) {
            $this->purge->person($dmzId, 'Purged on the Sun DMZ');
        }
    }

    private function question(array $item): void
    {
        $school = $this->school($item['school']);
        $question = Question::firstOrCreate(
            ['school_id' => $school->id, 'serial' => $item['serial']],
            ['current_version' => $item['version']],
        );
        QuestionVersion::firstOrCreate(['question_id' => $question->id, 'version' => $item['version']], ['content' => $item['content']]);
        $question->update([
            'current_version' => max($question->current_version, $item['version']),
            'objective_code' => $item['objective_code'] ?? $question->objective_code,
            'concentration_code' => $item['concentration_code'] ?? $question->concentration_code,
        ]);
    }
}
