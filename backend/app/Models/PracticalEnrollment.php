<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A practical enrollment (intent/36): the course bundle NexusLMS sent for
 * one enrollment, and the student's preferred date and locations. Held on
 * the Sun and pushed only to instructor DMZs (intent/32 decision 125).
 */
class PracticalEnrollment extends Model
{
    public const STATUSES = ['open', 'closed', 'withdrawn'];

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['student' => 'array', 'course' => 'array', 'lessons' => 'array', 'preferences' => 'array', 'lms_updated_at' => 'datetime'];
    }

    /** What the Sun pushes to an instructor DMZ. */
    public function toPush(): array
    {
        return [
            'kind' => 'practical_enrollment', 'seq' => $this->seq,
            'school' => ['uid' => $this->school_uid, 'name' => $this->school_name],
            'lms_enrollment_id' => $this->lms_enrollment_id, 'code' => $this->code, 'status' => $this->status,
            'customer_id' => $this->customer_id, 'company_code' => $this->company_code, 'student' => $this->student, 'course' => $this->course,
            'lessons' => $this->lessons, 'preferences' => $this->preferences,
            'lms_updated_at' => $this->lms_updated_at?->toIso8601ZuluString(),
        ];
    }

    /**
     * What the kiosk needs before and at the class (user 2026-12-29): when
     * the student is free, who brings each piece of gear, their notes, and
     * their answer to the class email.
     */
    public function readiness(): array
    {
        $pr = (array) ($this->preferences ?? []);

        return [
            'availability' => $pr['availability'] ?? null,
            'gear' => (object) ($pr['gear'] ?? []),
            'notes' => $pr['notes'] ?? null,
            'rsvp' => isset($pr['rsvp']) ? (object) $pr['rsvp'] : null,
        ];
    }

    /** The student's name for lists: first name and last name. */
    public function studentName(): string
    {
        return trim(($this->student['first_name'] ?? '').' '.($this->student['last_name'] ?? ''));
    }
}
