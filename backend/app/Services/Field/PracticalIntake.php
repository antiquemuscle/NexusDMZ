<?php

namespace App\Services\Field;

use App\Models\PracticalEnrollment;

/**
 * On the instructor DMZ: what the Sun pushes (stage 2). Each practical
 * enrollment arrives whole, with the Sun's position; an older position never
 * overwrites a newer one.
 */
class PracticalIntake
{
    /** @return array{applied: int, skipped: int} */
    public function apply(array $items): array
    {
        $applied = $skipped = 0;
        foreach ($items as $item) {
            $e = PracticalRules::cleanEnrollment($item);
            $row = PracticalEnrollment::where('school_uid', $item['school']['uid'])->where('lms_enrollment_id', $e['lms_enrollment_id'])->first();
            if ($row && $row->seq >= (int) $item['seq']) {
                $skipped++;

                continue;
            }
            $data = ['school_name' => $item['school']['name'], 'code' => $e['code'], 'status' => $e['status'], 'customer_id' => $e['customer_id'], 'company_code' => $e['company_code'] ?? null,
                'student' => $e['student'], 'course' => $e['course'], 'lessons' => $e['lessons'],
                'bundle_hash' => hash('sha256', json_encode([$e['status'], $e['customer_id'], $e['student'], $e['course'], $e['lessons'], $e['code'], $e['company_code'] ?? null])),
                'preferences' => isset($item['preferences']) ? PracticalRules::cleanPreferences($item['preferences']) : null,
                'lms_updated_at' => $item['lms_updated_at'] ?? null, 'seq' => (int) $item['seq']];
            // A code moved from another enrollment (rare): the newer one keeps it.
            PracticalEnrollment::where('code', $e['code'])->when($row, fn ($q) => $q->where('id', '!=', $row->id))->delete();
            $row ? $row->update($data) : PracticalEnrollment::create($data + ['school_uid' => $item['school']['uid'], 'lms_enrollment_id' => $e['lms_enrollment_id']]);
            $applied++;
        }

        return ['applied' => $applied, 'skipped' => $skipped];
    }
}
