<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\FieldClaim;
use App\Models\FieldClass;
use App\Models\FieldClientKey;
use App\Models\Instructor;
use App\Models\PracticalEnrollment;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Claiming lessons, the package, and releasing (API 4.3, 4.3a, 4.4). */
class Claims
{
    public function __construct(private Lookup $lookup) {}

    /**
     * Claim lessons of one enrollment; each is claimed or refused on its own.
     *
     * @param  list<int>|'all_available'  $lessonIds
     * @return array{claimed: list<FieldClaim>, refused: list<array>}
     */
    public function claim(Instructor $i, PracticalEnrollment $p, array|string $lessonIds, ?FieldClass $class = null): array
    {
        $claimed = $refused = [];
        if ($p->status !== 'open') {
            return ['claimed' => [], 'refused' => [['lesson_id' => null, 'code' => 'enrollment_closed']]];
        }
        $lessons = collect($p->lessons)->keyBy('lesson_id');
        $ids = $lessonIds === 'all_available' ? $lessons->keys()->all() : array_values(array_unique(array_map('intval', $lessonIds)));
        foreach ($ids as $id) {
            $lesson = $lessons->get($id);
            if (! $lesson) {
                $refused[] = ['lesson_id' => $id, 'code' => 'no_such_lesson'];

                continue;
            }
            $result = DB::transaction(function () use ($i, $p, $lesson, $class) {
                // An expired claim gives the lesson back first.
                $expired = FieldClaim::where('practical_enrollment_id', $p->id)->where('lesson_id', $lesson['lesson_id'])->where('status', 'active')
                    ->where('expires_at', '<=', now())->lockForUpdate()->get();
                foreach ($expired as $old) {
                    $old->update(['status' => 'released', 'released_at' => now(), 'released_by' => 'expired']);
                    app(Dispatch::class)->studentDone($old, 'expired'); // its class may now be over for the student
                }
                $state = $this->lookup->lessonState($p, $lesson['lesson_id'], $i);
                if ($state['status'] === 'mine') {
                    return FieldClaim::where('uid', $state['claim_id'])->sole(); // already theirs: the same claim
                }
                if (! Lookup::claimable($state['status'])) {
                    return ['lesson_id' => $lesson['lesson_id'], 'code' => $state['status'] === 'claimed' ? 'already_claimed' : "lesson_{$state['status']}"]
                        + (isset($state['claimed_by']) ? ['claimed_by' => $state['claimed_by']] : []);
                }
                $attempt = FieldClaim::where('practical_enrollment_id', $p->id)->where('lesson_id', $lesson['lesson_id'])->where('status', 'completed')->count() + 1;
                try {
                    return FieldClaim::create([
                        'practical_enrollment_id' => $p->id, 'lesson_id' => $lesson['lesson_id'], 'version' => $lesson['version'], 'attempt' => $attempt,
                        'instructor_id' => $i->id, 'field_class_id' => $class?->id,
                        'expires_at' => $class ? $class->expires_at : now()->addDays(FieldClaim::DAYS),
                    ]);
                } catch (UniqueConstraintViolationException) {
                    return ['lesson_id' => $lesson['lesson_id'], 'code' => 'already_claimed'];
                }
            });
            if ($result instanceof FieldClaim) {
                if ($result->wasRecentlyCreated) {
                    AuditEntry::record('lesson_claimed', "practical {$p->code}", ['claim' => $result->uid, 'lesson_id' => $result->lesson_id, 'attempt' => $result->attempt, 'class' => $class?->uid], $i->email);
                }
                $claimed[] = $result;
            } else {
                $refused[] = $result;
            }
        }

        return ['claimed' => $claimed, 'refused' => $refused];
    }

    /** The package for these claims of one enrollment (API 4.4). @param list<FieldClaim> $claims */
    public function package(PracticalEnrollment $p, array $claims, Instructor $i, ?FieldClientKey $key): array
    {
        $lessons = collect($p->lessons)->keyBy('lesson_id');
        $expires = collect($claims)->min(fn ($c) => $c->expires_at);

        return [
            'package_id' => 'pkg_'.Str::lower((string) Str::ulid()),
            'issued_at' => now()->toIso8601ZuluString(),
            'expires_at' => $expires ? Carbon::parse($expires)->toIso8601ZuluString() : null,
            'store_offline' => (bool) $key?->offlinePackages() && ! $i->isExternal(), // web pages (no key): never
            'wipe_hours_after_recorded' => 24,
            'code' => $p->code,
            'student' => ['first_name' => $p->student['first_name'] ?? '', 'last_name' => $p->student['last_name'] ?? ''],
            'school' => ['id' => $p->school_uid, 'name' => $p->school_name],
            'customer_id' => $p->customer_id,
            'course' => $p->course,
            'readiness' => $p->readiness(),
            'claims' => array_map(function (FieldClaim $c) use ($lessons) {
                $l = $lessons->get($c->lesson_id) ?? [];

                return ['claim_id' => $c->uid, 'lesson_id' => $c->lesson_id, 'version' => $c->version, 'attempt' => $c->attempt,
                    'expires_at' => $c->expires_at->toIso8601ZuluString(), 'title' => $l['title'] ?? '', 'template' => $l['template'] ?? null,
                    'expected_hours' => $l['expected_hours'] ?? null, 'required_documents' => $l['required_documents'] ?? [], 'items' => $l['items'] ?? []];
            }, $claims),
        ];
    }

    public function release(FieldClaim $c, string $by, ?string $reason = null): bool
    {
        if ($c->status !== 'active' || $c->results()->exists()) {
            return false;
        }
        $c->update(['status' => 'released', 'released_at' => now(), 'released_by' => $by]);
        AuditEntry::record('lesson_claim_released', "practical {$c->enrollment->code}", array_filter(['claim' => $c->uid, 'lesson_id' => $c->lesson_id, 'reason' => $reason]), $by);

        return true;
    }

    /**
     * Claims past their expiry (7 days after the session date) are released
     * on a schedule (2026-12-26), and NexusLMS told for each student of a
     * dispatched class, so no "When and where" stays locked on an old date.
     *
     * @return int claims released
     */
    public function expire(): int
    {
        $n = 0;
        FieldClaim::with('enrollment')->where('status', 'active')->where('expires_at', '<=', now())->orderBy('id')
            ->each(function (FieldClaim $c) use (&$n) {
                if ($c->results()->exists()) {
                    return; // a result is on its way; the answer ends it
                }
                $c->update(['status' => 'released', 'released_at' => now(), 'released_by' => 'expired']);
                AuditEntry::record('lesson_claim_expired', "practical {$c->enrollment->code}", ['claim' => $c->uid, 'lesson_id' => $c->lesson_id], 'scheduler');
                app(Dispatch::class)->studentDone($c, 'expired');
                $n++;
            });

        return $n;
    }

    /** Give a whole class up: its claims without results are released; a dispatched class is cancelled and NexusLMS told. */
    public function releaseClass(FieldClass $class, string $by): int
    {
        $released = 0;
        foreach ($class->claims()->with('enrollment')->where('status', 'active')->get() as $c) {
            $released += (int) $this->release($c, $by);
        }
        $class->update(['released_at' => now()]);
        app(Dispatch::class)->classReleased($class); // the students choose again
        AuditEntry::record('field_session_released', "session {$class->uid}", ['claims_released' => $released], $by);

        return $released;
    }

    public function openClass(Instructor $i, ?string $label, string $date): FieldClass
    {
        return FieldClass::create(['instructor_id' => $i->id, 'label' => $label, 'session_date' => $date,
            'expires_at' => Carbon::parse($date)->endOfDay()->addDays(FieldClass::DAYS_AFTER)]);
    }
}
