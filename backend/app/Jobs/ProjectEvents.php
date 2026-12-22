<?php

namespace App\Jobs;

use App\Models\Answer;
use App\Models\AuditEntry;
use App\Models\Certificate;
use App\Models\Enrollment;
use App\Models\Event;
use App\Models\Group;
use App\Models\GroupMembership;
use App\Models\GroupSeat;
use App\Models\License;
use App\Models\Person;
use App\Models\SchoolStudent;
use App\Services\Feed;
use App\Services\Relay\CertificateFiles;
use App\Services\Seats;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Turns a school's stored, not-yet-projected events into the read tables,
 * in the order they happened. An event whose student isn't registered (or
 * was purged) is marked with the error and left; everything else carries
 * on. One job per school at a time.
 */
class ProjectEvents implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable, Queueable;

    public int $tries = 5;

    public function __construct(public int $schoolId) {}

    public function uniqueId(): string
    {
        return (string) $this->schoolId;
    }

    public function handle(Feed $feed): void
    {
        Event::where('school_id', $this->schoolId)->whereNull('projected_at')->whereNull('projection_error')
            ->orderBy('occurred_at')->orderBy('id')
            ->chunkById(500, function ($events) use ($feed) {
                foreach ($events as $event) {
                    DB::transaction(function () use ($event, $feed) {
                        $error = $this->project($event);
                        $event->forceFill(['projected_at' => $error ? null : now(), 'projection_error' => $error])->saveQuietly();
                        if (! $error) {
                            $feed->event($event); // consoles read it from the feed (docs/api/console.md)
                        }
                    });
                }
            });
    }

    /** @return string|null an error, or null when projected */
    private function project(Event $event): ?string
    {
        $p = $event->payload;
        $at = Carbon::parse($event->occurred_at);
        // Round 6: one seat, with no student lookup needed.
        if ($event->type === 'seat.changed') {
            Seats::project($event);

            return null;
        }
        // Round 5 (decision 93): a group's status and seats, with no student.
        if ($event->type === 'group.updated' || $event->type === 'group.seats') {
            $group = Group::firstOrNew(['school_id' => $event->school_id, 'lms_group_id' => $p['lms_group_id']]);
            if ($event->type === 'group.updated') {
                $group->fill(['name' => $p['group_name'], 'sharing' => $p['sharing'] ?? null, 'status' => $p['status'], 'managers' => $p['managers'] ?? null]);
                if ($group->company_source !== 'dmz') { // a link made at the Sun stays (decision 94)
                    $group->company_id = $p['company_id'] ?? null;
                }
                $group->save();

                return null;
            }
            if (! $group->exists) {
                $group->fill(['name' => 'Group '.$p['lms_group_id']])->save();
            }
            $seat = GroupSeat::firstOrNew(['group_id' => $group->id, 'lms_course_id' => $p['lms_course_id']]);
            if ($seat->counted_at && $seat->counted_at->gt($at)) {
                return null; // an older count arriving late
            }
            $seat->fill([
                'school_id' => $event->school_id, 'course_code' => $p['course_code'] ?? null, 'course_title' => $p['course_title'] ?? null,
                'total' => $p['total'], 'used' => $p['used'], 'remaining' => $p['remaining'], 'owed' => (int) ($p['owed'] ?? 0), 'counted_at' => $at,
            ])->save();

            return null;
        }
        $person = Person::where('dmz_id', $p['dmz_student_id'] ?? '')->first();
        if (! $person) {
            return 'unknown_student';
        }
        switch ($event->type) {
            case 'group.joined':
                $group = Group::firstOrNew(['school_id' => $event->school_id, 'lms_group_id' => $p['lms_group_id']]);
                $group->name = $p['group_name'];
                if ($group->company_source !== 'dmz') { // a link made at the Sun stays (decision 94)
                    $group->company_id = $p['company_id'] ?? null;
                }
                $group->save();
                // A student is in one group at a time (NexusLMS Groups): joining closes the last one.
                GroupMembership::where('school_id', $event->school_id)->where('person_id', $person->id)->whereNull('left_at')
                    ->where('group_id', '!=', $group->id)->update(['left_at' => $at]);
                GroupMembership::firstOrCreate(
                    ['school_id' => $event->school_id, 'person_id' => $person->id, 'group_id' => $group->id, 'left_at' => null],
                    ['joined_at' => $at],
                );

                return null;

            case 'group.left':
                $group = Group::where('school_id', $event->school_id)->where('lms_group_id', $p['lms_group_id'])->first();
                if ($group) {
                    GroupMembership::where('person_id', $person->id)->where('group_id', $group->id)->whereNull('left_at')->update(['left_at' => $at]);
                }

                return null;

            case 'student.status':
                // Round 11: the login's status as NexusLMS last reported it (an older one arriving late is kept out).
                $login = SchoolStudent::where('school_id', $event->school_id)->where('lms_user_id', $p['lms_user_id'])->first();
                if ($login && (! $login->status_at || ! $login->status_at->gt($at))) {
                    $login->update(['active' => (bool) $p['active'], 'status_at' => $at, 'status_source' => $p['source'] ?? null, 'status_reason' => $p['reason'] ?? null, 'status_category' => $p['category'] ?? null]);
                }

                return null;

            case 'student.merged':
            case 'student.unmerged':
                // Duplicate resolution (2026-12-22): the person NexusLMS retired in favour of another, or the rollback of it.
                $merged = $event->type === 'student.merged';
                if (! $person->merged_at || ! $person->merged_at->gt($at)) {
                    $person->update(['merged_into' => $merged ? $p['merged_into'] : null, 'merged_at' => $at]);
                    SchoolStudent::where('person_id', $person->id)->update($merged
                        ? ['duplicate_resolution' => 'same_person', 'possible_duplicate_at' => null]
                        : ['duplicate_resolution' => null]);
                    if ($merged) {
                        $into = Person::where('dmz_id', $p['merged_into'])->value('id');
                        if ($into) { // the kept person's logins are no longer a possible duplicate of this one
                            SchoolStudent::where('person_id', $into)->whereNotNull('possible_duplicate_at')->update(['possible_duplicate_at' => null, 'duplicate_resolution' => 'same_person']);
                        }
                    }
                    AuditEntry::record($merged ? 'student_merged' : 'student_unmerged', "student {$person->dmz_id}", array_filter([
                        'merged_into' => $p['merged_into'] ?? null, 'request' => $p['request'] ?? null, 'investigation' => $p['investigation'] ?? null,
                    ]), 'NexusLMS');
                }

                return null;

            case 'enrollment.created':
                $enrollment = Enrollment::updateOrCreate(
                    ['school_id' => $event->school_id, 'lms_enrollment_id' => $p['lms_enrollment_id']],
                    [
                        'person_id' => $person->id,
                        'lms_course_id' => $p['lms_course_id'],
                        'course_code' => $p['course_code'] ?? null,
                        'course_title' => $p['course_title'] ?? null,
                        'company_id' => $p['company_id'] ?? null,
                        'lms_group_id' => $p['lms_group_id'] ?? null,
                        'ean' => $p['ean'] ?? null, // null = RETAIL
                        // Consent (NexusLMS intent/34): null = the school does not ask; false until the student shares it.
                        'shared' => $p['shared'] ?? null,
                        'status' => $p['status'],
                        'enrolled_at' => $p['enrolled_at'] ?? $at,
                        'expires_at' => $p['expires_at'] ?? null,
                        'status_at' => $at,
                    ],
                );
                DB::table('enrollment_history')->insert(['enrollment_id' => $enrollment->id, 'status' => $p['status'], 'at' => $at, 'created_at' => now(), 'updated_at' => now()]);
                self::progress($enrollment, $p, $at);

                return null;

            case 'enrollment.status_changed':
                $enrollment = Enrollment::where('school_id', $event->school_id)->where('lms_enrollment_id', $p['lms_enrollment_id'])->first();
                if (! $enrollment) {
                    return 'unknown_enrollment';
                }
                // Out-of-order arrivals never move an enrollment back in time.
                if (! $enrollment->status_at || $at->gte($enrollment->status_at)) {
                    $enrollment->update(array_filter([
                        'status' => $p['status'],
                        'final_score' => $p['final_score'] ?? null,
                        'expires_at' => $p['expires_at'] ?? null,
                        'ean' => $p['ean'] ?? null, // set once the order gives it; never cleared
                        'status_at' => $at,
                    ], fn ($v) => $v !== null));
                }
                if (array_key_exists('shared', $p) && $p['shared'] !== null && $enrollment->shared === null) {
                    // A school that started asking: the flag arrives with the next change.
                    $enrollment->update(['shared' => (bool) $p['shared']]);
                }
                self::progress($enrollment, $p, $at);
                DB::table('enrollment_history')->insert(['enrollment_id' => $enrollment->id, 'status' => $p['status'], 'final_score' => $p['final_score'] ?? null, 'at' => $at, 'created_at' => now(), 'updated_at' => now()]);

                return null;

            case 'enrollment.progress':
                $enrollment = Enrollment::where('school_id', $event->school_id)->where('lms_enrollment_id', $p['lms_enrollment_id'])->first();
                if (! $enrollment) {
                    return 'unknown_enrollment';
                }
                self::progress($enrollment, $p, $at);

                return null;

            case 'enrollment.sharing_changed':
                $enrollment = Enrollment::where('school_id', $event->school_id)->where('lms_enrollment_id', $p['lms_enrollment_id'])->first();
                if (! $enrollment) {
                    return 'unknown_enrollment';
                }
                // The latest decision wins; an older one arriving late changes nothing.
                if (! $enrollment->shared_at || $at->gte($enrollment->shared_at)) {
                    $enrollment->update(['shared' => (bool) $p['shared'], 'shared_at' => $at, 'agreement_version' => $p['agreement_version'] ?? null]);
                }

                return null;

            case 'certificate.changed':
                $cert = Certificate::firstOrNew(['school_id' => $event->school_id, 'lms_certificate_id' => $p['lms_certificate_id']]);
                if ($cert->changed_at && $cert->changed_at->gt($at)) {
                    return null; // an older state arriving late
                }
                $cert->fill([
                    'person_id' => $person->id, 'lms_enrollment_id' => $p['lms_enrollment_id'] ?? null, 'number' => $p['number'] ?? null,
                    'issued_at' => $p['issued_at'] ?? null, 'expires_at' => $p['expires_at'] ?? null, 'cancelled_at' => $p['cancelled_at'] ?? null,
                    'changed_at' => $at,
                ]);
                if (array_key_exists('version', $p)) { // NexusLMS intent/37 R5; an older NexusLMS sends only the above
                    $cert->fill([
                        'version' => $p['version'], 'certificate_name' => $p['certificate_name'] ?? null, 'course_code' => $p['course_code'] ?? null,
                        'course_title' => $p['course_title'] ?? null, 'completed_on' => $p['completed_on'] ?? null, 'instructor' => $p['instructor'] ?? null,
                        'ean' => $p['ean'] ?? null, 'official_sha256' => $p['official_sha256'] ?? null,
                        'redacted_sha256' => $p['redacted']['sha256'] ?? null, 'redacted_size' => $p['redacted']['size'] ?? null,
                        'fields_redacted' => $p['redacted']['fields_redacted'] ?? null,
                    ]);
                }
                $cert->save();

                return null;

            case 'certificate.withdrawn':
                // NexusLMS 2026-12-21: gone from the DMZs, row and redacted copy (Sun and satellites alike).
                CertificateFiles::withdraw($event->school_id, (int) $p['lms_certificate_id']);

                return null;

            case 'license.changed':
            case 'license.removed':
                $license = License::firstOrNew(['school_id' => $event->school_id, 'lms_license_id' => $p['lms_license_id']]);
                if ($license->changed_at && $license->changed_at->gt($at)) {
                    return null;
                }
                $license->fill($event->type === 'license.removed'
                    ? ['person_id' => $person->id, 'removed_at' => $at, 'shared' => false, 'changed_at' => $at]
                    : [
                        'person_id' => $person->id, 'state' => $p['state'] ?? null, 'number' => $p['number'] ?? null,
                        'expires_on' => $p['expires_on'] ?? null, 'is_home' => (bool) ($p['is_home'] ?? false),
                        'shared' => (bool) $p['shared'], 'agreement_version' => $p['agreement_version'] ?? null,
                        'removed_at' => null, 'changed_at' => $at,
                    ])->save();

                return null;

            case 'question.answered':
                Answer::create([
                    'school_id' => $event->school_id,
                    'person_id' => $person->id,
                    'lms_enrollment_id' => $p['lms_enrollment_id'] ?? null,
                    'serial' => $p['serial'],
                    'version' => $p['version'],
                    'correct' => (bool) $p['correct'],
                    'seconds' => $p['seconds'] ?? null,
                    'kind' => $p['kind'],
                    'answered_at' => $at,
                ]);

                return null;
        }

        return 'unknown_type';
    }

    /**
     * Steps done of the course's steps and the student's percentage, when the
     * event carries them; an older count arriving late changes nothing.
     */
    private static function progress(Enrollment $enrollment, array $p, $at): void
    {
        if (! isset($p['steps_completed'], $p['steps_total'])) {
            return; // an older NexusLMS
        }
        if (! $enrollment->progress_at || $at->gte($enrollment->progress_at)) {
            $enrollment->update([
                'steps_completed' => (int) $p['steps_completed'],
                'steps_total' => (int) $p['steps_total'],
                // Null from an older NexusLMS: the console falls back to the steps.
                'progress_pct' => isset($p['progress_pct']) ? (int) $p['progress_pct'] : null,
                'progress_at' => $at,
            ]);
        }
    }
}
