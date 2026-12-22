<?php

namespace App\Services;

use App\Models\Enrollment;
use App\Models\Event;
use App\Models\FeedItem;
use App\Models\Group;
use App\Models\Person;
use App\Models\Seat;
use Illuminate\Support\Arr;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The feed consoles read "since my last position" (intent/32 decision 28;
 * docs/api/console.md). A row is written when an event is placed in the
 * tables, when a registration changes a student or adds a login, and when
 * a student is purged.
 *
 * Positions are handed out one writer at a time (a transaction-level
 * advisory lock held until commit), so position N is always committed
 * before N+1 exists. That is what lets a reader trust "everything up to
 * the newest position I saw" and never skip a row that committed late.
 */
class Feed
{
    private const LOCK = 732101; // any constant; one lock for the whole feed

    public function append(?int $schoolId, string $type, ?string $dmzId, ?string $companyId, array $data, mixed $occurredAt, ?int $eventId = null): FeedItem
    {
        return DB::transaction(function () use ($schoolId, $type, $dmzId, $companyId, $data, $occurredAt, $eventId) {
            DB::statement('SELECT pg_advisory_xact_lock(?)', [self::LOCK]);

            return FeedItem::create([
                'school_id' => $schoolId,
                'type' => $type,
                'dmz_id' => $dmzId,
                'company_id' => $companyId,
                'data' => $data,
                'occurred_at' => $occurredAt,
                'event_id' => $eventId, // the Sun pushes the original event on to satellites
                'created_at' => now(),
            ]);
        });
    }

    /** An event just placed in the tables, with its company worked out from them. */
    public function event(Event $event): FeedItem
    {
        $p = $event->payload;
        $enrollmentCompany = fn () => isset($p['lms_enrollment_id'])
            ? Enrollment::where('school_id', $event->school_id)->where('lms_enrollment_id', $p['lms_enrollment_id'])->value('company_id')
            : null;
        $company = match ($event->type) {
            'enrollment.created' => $p['company_id'] ?? null,
            // The group's company as the Sun holds it (a link made at the Sun wins, decision 94).
            'group.joined', 'group.left', 'group.updated', 'group.seats', 'seat.changed' => Group::where('school_id', $event->school_id)->where('lms_group_id', $p['lms_group_id'])->value('company_id'),
            'enrollment.status_changed', 'enrollment.sharing_changed', 'enrollment.progress', 'question.answered', 'certificate.changed', 'certificate.withdrawn' => $enrollmentCompany(),
            default => null,
        };
        $data = Arr::except($p, ['dmz_student_id', 'lms_user_id', 'company_id']);
        // A license no longer shared (or removed): only its ID, so an employer that had it can drop it (user, 2026-12-14).
        if ($event->type === 'license.removed' || ($event->type === 'license.changed' && empty($p['shared']))) {
            $data = ['lms_license_id' => $p['lms_license_id'], 'withdrawn' => true];
        }
        // A certificate withdrawn (NexusLMS 2026-12-21): only its IDs, so a console that kept it can delete it.
        if ($event->type === 'certificate.withdrawn') {
            $data = ['lms_certificate_id' => $p['lms_certificate_id'], 'lms_enrollment_id' => $p['lms_enrollment_id'] ?? null, 'withdrawn' => true];
        }
        if ($event->type === 'seat.changed') {
            // The student a used or owed seat pays for, by DMZ ID (the row follows the group's company).
            $data['dmz_student_id'] = Seat::where('uid', $p['seat_id'])->value('dmz_id');
        }
        foreach (['enrolled_at', 'expires_at'] as $field) { // times in UTC with Z, like every console answer
            if (! empty($data[$field])) {
                $data[$field] = Carbon::parse($data[$field])->utc()->toIso8601ZuluString();
            }
        }

        return $this->append($event->school_id, $event->type, $p['dmz_student_id'] ?? null, $company, $data, $event->occurred_at, $event->id);
    }

    /** A student's names or contacts, as registered (new, or changed). */
    public function student(Person $person, int $schoolId): FeedItem
    {
        return $this->append($schoolId, 'student.updated', $person->dmz_id, null, self::studentData($person), now());
    }

    /** A purge: the student's rows leave the feed, and consoles are told to drop them. */
    public function purged(string $dmzId): void
    {
        DB::transaction(function () use ($dmzId) {
            FeedItem::where('dmz_id', $dmzId)->delete();
            $this->append(null, 'student.purged', $dmzId, null, [], now());
        });
    }

    /** @return array{first_name: string, last_name: string, emails: list<string>, phones: list<string>} */
    public static function studentData(Person $person): array
    {
        $contacts = $person->contacts()->orderBy('id')->get(['kind', 'value']);

        return [
            'first_name' => $person->first_name,
            'last_name' => $person->last_name,
            'emails' => $contacts->where('kind', 'email')->pluck('value')->values()->all(),
            'phones' => $contacts->where('kind', 'phone')->pluck('value')->map(fn ($v) => '+'.$v)->values()->all(),
            // A duplicate resolved (2026-12-22): the DMZ ID of the person this record was retired in favour of.
            'merged_into' => $person->merged_into,
        ];
    }
}
