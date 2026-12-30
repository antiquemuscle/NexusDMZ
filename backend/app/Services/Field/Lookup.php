<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\FieldClaim;
use App\Models\FieldResult;
use App\Models\Instructor;
use App\Models\PracticalEnrollment;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Finding an enrollment by its practical code (API 4.2). A typed code needs
 * the last name too; a wrong code and a wrong name get the same answer; ten
 * misses in an hour lock the instructor's lookups until Operations unlocks
 * them. Every lookup is audited.
 */
class Lookup
{
    public const MISSES = 10;

    /** XXXX-XXXX-XXXX from whatever was typed or scanned (case and dashes don't matter). */
    public static function normalizeCode(string $code): string
    {
        $c = strtoupper(preg_replace('/[^A-Za-z0-9]/', '', $code));

        return strlen($c) === 12 ? implode('-', str_split($c, 4)) : $c;
    }

    private static function sameName(string $a, string $b): bool
    {
        $n = fn ($s) => preg_replace('/\s+/', ' ', Str::lower(trim(Str::ascii($s))));

        return $n($a) !== '' && $n($a) === $n($b);
    }

    public function isLocked(Instructor $i): bool
    {
        return $i->lookup_locked_at !== null;
    }

    /** The enrollment, or null (counted as a miss). */
    public function find(Instructor $i, string $code, ?string $lastName, bool $scanned): ?PracticalEnrollment
    {
        $code = self::normalizeCode($code);
        $p = PracticalEnrollment::where('code', $code)->where('status', '!=', 'withdrawn')->first();
        $found = $p && ($scanned || ($lastName !== null && self::sameName($lastName, $p->student['last_name'] ?? '')));
        DB::table('field_lookups')->insert(['instructor_id' => $i->id, 'found' => $found, 'created_at' => now()]);
        AuditEntry::record('enrollment_lookup', $found ? "practical {$p->code}" : null, ['code' => $code, 'found' => $found, 'scanned' => $scanned], $i->email);
        if (! $found) {
            $misses = DB::table('field_lookups')->where('instructor_id', $i->id)->where('found', false)->where('created_at', '>', now()->subHour())->count();
            if ($misses >= self::MISSES) {
                $i->forceFill(['lookup_locked_at' => now()])->save();
                AuditEntry::record('instructor_lookups_locked', "instructor {$i->uid}", ['misses_in_an_hour' => $misses], 'lookup');
            }

            return null;
        }

        return $p;
    }

    /** What the instructor sees after a lookup: the enrollment and each lesson's state. */
    public function view(PracticalEnrollment $p, Instructor $i): array
    {
        return [
            'code' => $p->code,
            'status' => $p->status,
            'student' => ['first_name' => $p->student['first_name'] ?? '', 'last_name' => $p->student['last_name'] ?? ''],
            'school' => ['id' => $p->school_uid, 'name' => $p->school_name],
            'customer_id' => $p->customer_id,
            'course' => $p->course,
            'readiness' => $p->readiness(),
            'lessons' => array_map(fn ($l) => ['lesson_id' => $l['lesson_id'], 'version' => $l['version'], 'title' => $l['title']] + $this->lessonState($p, $l['lesson_id'], $i), $p->lessons),
        ];
    }

    /**
     * available | claimed (by someone else, name only) | mine | awaiting_record
     * (results sent, not yet in NexusLMS) | retest_needed | held | passed.
     */
    public function lessonState(PracticalEnrollment $p, int $lessonId, ?Instructor $i = null): array
    {
        $claim = FieldClaim::with('instructor')->where('practical_enrollment_id', $p->id)->where('lesson_id', $lessonId)->live()->first();
        if ($claim) {
            return $claim->instructor_id === $i?->id ? ['status' => 'mine', 'claim_id' => $claim->uid] : ['status' => 'claimed', 'claimed_by' => $claim->instructor->name];
        }
        $last = FieldResult::where('practical_enrollment_id', $p->id)->where('lesson_id', $lessonId)->where('kind', 'attempt')->latest('id')->first();
        if (! $last) {
            return ['status' => 'available'];
        }
        if ($last->status !== 'recorded') {
            return ['status' => $last->status === 'refused' ? 'available' : 'awaiting_record'];
        }

        // A dismissal ("held") stays closed until a school admin allows a retest in NexusLMS (2026-12-26).
        $retests = collect($p->lessons)->firstWhere('lesson_id', $lessonId)['retests_allowed'] ?? [];
        if ($last->outcome === 'held' && in_array(strtolower($last->uid), (array) $retests, true)) {
            return ['status' => 'retest_needed'];
        }

        return ['status' => match ($last->outcome) {
            'passed' => 'passed', 'held' => 'held', default => 'retest_needed'
        }];
    }

    public static function claimable(string $status): bool
    {
        return in_array($status, ['available', 'retest_needed'], true);
    }
}
