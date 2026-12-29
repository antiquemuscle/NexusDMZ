<?php

namespace App\Services;

/**
 * The events NexusDMZ accepts (intent/32 decision 3; round 1 = the decided
 * first set). Each type's payload rules, as Laravel validation. Every
 * student event carries the DMZ student ID (decision 21) and the NexusLMS
 * user id. Format versions accepted: the current and the one before
 * (intent/32 "Format version").
 */
final class EventTypes
{
    public const FORMAT_VERSIONS = ['1'];

    /** @return array<string, array<string, mixed>> */
    public static function rules(): array
    {
        $student = ['dmz_student_id' => ['required', 'string', 'max:30'], 'lms_user_id' => ['required', 'integer']];

        return [
            'group.joined' => $student + [
                'lms_group_id' => ['required', 'integer'],
                'group_name' => ['required', 'string', 'max:255'],
                'company_id' => ['nullable', 'string', 'max:64'],
            ],
            'group.left' => $student + [
                'lms_group_id' => ['required', 'integer'],
            ],
            // Round 5 (decision 93): a group's own status and its seats; no student.
            'group.updated' => [
                'lms_group_id' => ['required', 'integer'],
                'group_name' => ['required', 'string', 'max:255'],
                'company_id' => ['nullable', 'string', 'max:64'],
                'sharing' => ['nullable', 'string', 'max:20'],
                'status' => ['required', 'in:active,removed'],
                'managers' => ['nullable', 'integer', 'min:0'],
            ],
            'group.seats' => [
                'lms_group_id' => ['required', 'integer'],
                'lms_course_id' => ['required', 'integer'],
                'course_code' => ['nullable', 'string', 'max:255'],
                'course_title' => ['nullable', 'string', 'max:255'],
                'total' => ['required', 'integer'],
                'used' => ['required', 'integer', 'min:0'],
                'remaining' => ['required', 'integer'],
                'owed' => ['nullable', 'integer', 'min:0'], // round 6: seats owed for held enrollments
            ],
            // Round 6 (decisions 82, 87): one seat, by its permanent ID; no student details beyond NexusLMS IDs.
            'seat.changed' => [
                'seat_id' => ['required', 'string', 'regex:/^seat_[0-9a-z]{26}$/'],
                'lms_group_id' => ['required', 'integer'],
                'lms_course_id' => ['required', 'integer'],
                'course_code' => ['nullable', 'string', 'max:255'],
                'status' => ['required', 'in:available,used,owed,filled,revoked'],
                'source' => ['nullable', 'string', 'max:30'],
                'issued_from' => ['nullable', 'string', 'max:120'],
                'issued_by' => ['nullable', 'string', 'max:255'],
                'order_id' => ['nullable', 'string', 'max:120'],
                'lms_enrollment_id' => ['nullable', 'integer'],
                'lms_user_id' => ['nullable', 'integer'],
                'used_at' => ['nullable', 'date'],
                'revoked_at' => ['nullable', 'date'],
                'revoked_by' => ['nullable', 'string', 'max:255'],
                'reason' => ['nullable', 'string', 'max:2000'],
                'issued_at' => ['nullable', 'date'],
            ],
            'enrollment.created' => $student + [
                'lms_enrollment_id' => ['required', 'integer'],
                'lms_course_id' => ['required', 'integer'],
                'course_code' => ['nullable', 'string', 'max:255'],
                'course_title' => ['nullable', 'string', 'max:255'],
                'company_id' => ['nullable', 'string', 'max:64'],
                'lms_group_id' => ['nullable', 'integer'],
                'ean' => ['nullable', 'string', 'max:64'],
                'shared' => ['nullable', 'boolean'],
                'status' => ['required', 'string', 'max:30'],
                'enrolled_at' => ['nullable', 'date'],
                'expires_at' => ['nullable', 'date'],
                'steps_completed' => ['nullable', 'integer', 'min:0'],
                'steps_total' => ['nullable', 'integer', 'min:0'],
                'progress_pct' => ['nullable', 'integer', 'between:0,100'],
            ],
            'enrollment.status_changed' => $student + [
                'lms_enrollment_id' => ['required', 'integer'],
                'status' => ['required', 'string', 'max:30'],
                'final_score' => ['nullable', 'numeric', 'between:0,100'],
                'expires_at' => ['nullable', 'date'],
                'ean' => ['nullable', 'string', 'max:64'],
                'shared' => ['nullable', 'boolean'],
                'steps_completed' => ['nullable', 'integer', 'min:0'],
                'steps_total' => ['nullable', 'integer', 'min:0'],
                'progress_pct' => ['nullable', 'integer', 'between:0,100'],
            ],
            // User 2026-12-19: how far the student is, the course's top-level steps done of all of them.
            'enrollment.progress' => $student + [
                'lms_enrollment_id' => ['required', 'integer'],
                'steps_completed' => ['required', 'integer', 'min:0', 'lte:steps_total'],
                'steps_total' => ['required', 'integer', 'min:0'],
                // User 2026-12-20: the percentage the student sees (lesson play time); older NexusLMS leave it out.
                'progress_pct' => ['nullable', 'integer', 'between:0,100'],
            ],
            // NexusLMS intent/34 stage 5: the student's consent on one course (null = the school does not ask).
            'enrollment.sharing_changed' => $student + [
                'lms_enrollment_id' => ['required', 'integer'],
                'shared' => ['required', 'boolean'],
                'agreement_version' => ['nullable', 'integer', 'min:1'],
            ],
            // User 2026-12-14: a certificate issued for an enrollment (number and dates only; never the PDF here).
            // It is visible wherever its enrollment is.
            'certificate.changed' => $student + [
                'lms_certificate_id' => ['required', 'integer'],
                'lms_enrollment_id' => ['nullable', 'integer'],
                'number' => ['nullable', 'string', 'max:120'],
                'issued_at' => ['nullable', 'date'],
                'expires_at' => ['nullable', 'date'],
                'cancelled_at' => ['nullable', 'date'],
                // NexusLMS intent/37 R5 (2026-12-15): what it is and the redacted copy to come.
                'version' => ['nullable', 'integer', 'min:1'],
                'certificate_name' => ['nullable', 'string', 'max:255'],
                'course_code' => ['nullable', 'string', 'max:120'],
                'course_title' => ['nullable', 'string', 'max:255'],
                'completed_on' => ['nullable', 'date'],
                'instructor' => ['nullable', 'array'],
                'instructor.name' => ['nullable', 'string', 'max:255'],
                'instructor.licence' => ['nullable', 'string', 'max:40'],
                'instructor.ltc_licence' => ['nullable', 'string', 'max:40'],
                'ean' => ['nullable', 'string', 'max:64'],
                'official_sha256' => ['nullable', 'string', 'size:64'],
                'redacted' => ['nullable', 'array'],
                'redacted.sha256' => ['required_with:redacted', 'string', 'size:64'],
                'redacted.size' => ['required_with:redacted', 'integer', 'min:1', 'max:20971520'],
                'redacted.content_type' => ['nullable', 'string', 'max:100'],
                'redacted.fields_redacted' => ['nullable', 'array'],
            ],
            // User 2026-12-14: a license on the student's dashboard, with their tick (shown to their employers only when shared).
            'license.changed' => $student + [
                'lms_license_id' => ['required', 'integer'],
                'state' => ['nullable', 'string', 'max:10'],
                'number' => ['nullable', 'string', 'max:120'],
                'expires_on' => ['nullable', 'date'],
                'is_home' => ['nullable', 'boolean'],
                'shared' => ['required', 'boolean'],
                'agreement_version' => ['nullable', 'integer', 'min:1'],
            ],
            // NexusLMS 2026-12-21: the school's certificates are issued outside NexusLMS; this one is
            // withdrawn from the DMZs: its row and redacted copy are deleted, Sun and satellites.
            'certificate.withdrawn' => $student + [
                'lms_certificate_id' => ['required', 'integer'],
                'lms_enrollment_id' => ['nullable', 'integer'],
            ],
            'license.removed' => $student + [
                'lms_license_id' => ['required', 'integer'],
            ],
            // Duplicate resolution (2026-12-22): this person's logins were retired in favour of another person (unmerged: rolled back).
            'student.merged' => $student + [
                'merged_into' => ['required', 'string', 'max:40'],
                'request' => ['nullable', 'string', 'max:100'],
                'investigation' => ['nullable', 'string', 'max:100'],
            ],
            'student.unmerged' => $student + [
                'merged_into' => ['nullable', 'string', 'max:40'],
                'request' => ['nullable', 'string', 'max:100'],
            ],
            // Round 11 (NexusLMS intent/32 decision 148): a student's login at this school switched off or on.
            'student.status' => $student + [
                'active' => ['required', 'boolean'],
                'source' => ['nullable', 'string', 'max:20'], // dmz (a console) | lms | cleanup | load
                'reason' => ['nullable', 'string', 'max:2000'],
                'category' => ['nullable', 'string', 'max:40'], // the console's removal reason category
                'by' => ['nullable', 'string', 'max:255'],
            ],
            'question.answered' => $student + [
                'lms_enrollment_id' => ['nullable', 'integer'],
                'serial' => ['required', 'string', 'max:64'],
                'version' => ['required', 'integer', 'min:1'],
                'correct' => ['required', 'boolean'],
                'seconds' => ['nullable', 'integer', 'min:0'],
                'kind' => ['required', 'in:exam,practice,quiz'],
            ],
        ];
    }

    /** Fields that must never arrive (intent/32: these never leave NexusLMS). */
    public const FORBIDDEN_KEYS = ['password', 'identity_answers', 'identity_answer', 'staff_notes', 'note'];
}
