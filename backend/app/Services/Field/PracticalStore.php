<?php

namespace App\Services\Field;

use App\Models\PracticalEnrollment;
use App\Support\Seq;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Practical enrollments on the Sun (stage 2): stores what a school sends and
 * gives each change a position in the Sun's change sequence, which the push
 * to instructor DMZs follows. Writes are taken one at a time so positions
 * are committed in order and the push never skips one.
 */
class PracticalStore
{
    /** @return 'created'|'updated'|'unchanged' */
    public function putEnrollment(string $schoolUid, string $schoolName, array $e, ?string $lmsUpdatedAt): string
    {
        return $this->serial(function () use ($schoolUid, $schoolName, $e, $lmsUpdatedAt) {
            $hash = hash('sha256', json_encode([$e['status'], $e['customer_id'], $e['student'], $e['course'], $e['lessons'], $e['code'], $e['company_code'] ?? null]));
            $row = PracticalEnrollment::where('school_uid', $schoolUid)->where('lms_enrollment_id', $e['lms_enrollment_id'])->lockForUpdate()->first();
            if ($row && $row->bundle_hash === $hash && $row->school_name === $schoolName) {
                return 'unchanged';
            }
            if (PracticalEnrollment::where('code', $e['code'])->when($row, fn ($q) => $q->where('id', '!=', $row->id))->exists()) {
                throw new \InvalidArgumentException('code_in_use');
            }
            $data = ['school_name' => $schoolName, 'code' => $e['code'], 'status' => $e['status'], 'customer_id' => $e['customer_id'], 'company_code' => $e['company_code'] ?? null,
                'student' => $e['student'], 'course' => $e['course'], 'lessons' => $e['lessons'], 'bundle_hash' => $hash,
                'lms_updated_at' => $lmsUpdatedAt ? Carbon::parse($lmsUpdatedAt) : now(), 'seq' => Seq::next()];
            if ($row) {
                $row->update($data);

                return 'updated';
            }
            PracticalEnrollment::create($data + ['school_uid' => $schoolUid, 'lms_enrollment_id' => $e['lms_enrollment_id']]);

            return 'created';
        });
    }

    /** @return 'stored'|'unchanged'|'unknown_enrollment' */
    public function putPreferences(string $schoolUid, int $lmsEnrollmentId, array $prefs): string
    {
        return $this->serial(function () use ($schoolUid, $lmsEnrollmentId, $prefs) {
            $row = PracticalEnrollment::where('school_uid', $schoolUid)->where('lms_enrollment_id', $lmsEnrollmentId)->lockForUpdate()->first();
            if (! $row) {
                return 'unknown_enrollment';
            }
            if ($row->preferences == $prefs) {
                return 'unchanged';
            }
            $row->update(['preferences' => $prefs, 'seq' => Seq::next()]);

            return 'stored';
        });
    }

    private function serial(callable $fn): mixed
    {
        return DB::transaction(function () use ($fn) {
            DB::select('select pg_advisory_xact_lock(?)', [71_360_036]); // one practical write at a time

            return $fn();
        });
    }
}
