<?php

namespace App\Services\Field;

/**
 * The shape of a practical enrollment and of a preference record, as
 * validation rules (instructor API 4.3b and 4.4). Only these fields are
 * kept: whatever else arrives is dropped, so nothing about the student
 * beyond their name ever reaches the instructor DMZ.
 */
final class PracticalRules
{
    public const ITEM_KINDS = ['pass_fail', 'rating', 'score', 'number', 'hours', 'attachment', 'note'];

    /** @return array<string, mixed> rules for one enrollment under $p (e.g. "enrollments.*.") */
    public static function enrollment(string $p = ''): array
    {
        return [
            "{$p}lms_enrollment_id" => ['required', 'integer', 'min:1'],
            "{$p}code" => ['required', 'string', 'regex:/^[A-Z0-9]{4}-[A-Z0-9]{4}-[A-Z0-9]{4}$/'],
            "{$p}status" => ['required', 'in:open,closed,withdrawn'],
            "{$p}customer_id" => ['nullable', 'string', 'max:64'],
            // Round 10 (decision 133): the enrollment's company code, the first 3 letters of its EAN; none = RETAIL.
            "{$p}company_code" => ['nullable', 'string', 'regex:/^[A-Za-z]{3}$/'],
            "{$p}student" => ['required', 'array'],
            "{$p}student.first_name" => ['required', 'string', 'max:255'],
            "{$p}student.last_name" => ['required', 'string', 'max:255'],
            // Accepted from older senders and dropped (2026-12-26): no student email is kept.
            "{$p}student.email" => ['nullable', 'string', 'max:255'],
            "{$p}course" => ['required', 'array'],
            "{$p}course.id" => ['required', 'integer'],
            "{$p}course.title" => ['required', 'string', 'max:255'],
            "{$p}lessons" => ['present', 'array', 'max:50'],
            "{$p}lessons.*.lesson_id" => ['required', 'integer'],
            "{$p}lessons.*.version" => ['required', 'integer', 'min:1'],
            "{$p}lessons.*.title" => ['required', 'string', 'max:255'],
            "{$p}lessons.*.template" => ['nullable', 'string', 'max:40'],
            "{$p}lessons.*.expected_hours" => ['nullable', 'numeric', 'min:0'],
            "{$p}lessons.*.required_documents" => ['array'],
            "{$p}lessons.*.required_documents.*" => ['string', 'max:64'],
            // Dismissals a school admin allowed a retest for (2026-12-26): the lesson can be claimed again.
            "{$p}lessons.*.retests_allowed" => ['array', 'max:20'],
            "{$p}lessons.*.retests_allowed.*" => ['uuid'],
            "{$p}lessons.*.items" => ['present', 'array', 'max:100'],
            "{$p}lessons.*.items.*.key" => ['required', 'string', 'max:120'],
            "{$p}lessons.*.items.*.label" => ['required', 'string', 'max:255'],
            "{$p}lessons.*.items.*.kind" => ['required', 'in:'.implode(',', self::ITEM_KINDS)],
            "{$p}lessons.*.items.*.required_to_pass" => ['boolean'],
            "{$p}lessons.*.items.*.client_visible" => ['boolean'],
            "{$p}lessons.*.items.*.max" => ['nullable', 'numeric'],
            "{$p}lessons.*.items.*.pass_mark" => ['nullable', 'numeric'],
            "{$p}lessons.*.items.*.min" => ['nullable', 'numeric'],
            "{$p}lessons.*.items.*.document_type" => ['nullable', 'string', 'max:64'],
            "{$p}updated_at" => ['nullable', 'date'],
        ];
    }

    /**
     * Readiness on "When and where" (user 2026-12-29, Hal's /live-ready values
     * kept as they are): when the student is free, who brings each piece of
     * gear, notes, and the student's answer to the class email (RSVP).
     */
    public const AVAILABILITY = ['Any Day / Flexible', 'Weekdays Only (Mon-Fri)', 'Weekends Only (Sat-Sun)', 'Morning Preferred (08:00-12:00)', 'Afternoon Preferred (13:00-17:00)'];

    public const GEAR = [
        'firearm_provider' => ['STUDENT', 'SCHOOL_LOANER', 'RANGE_RENTAL', 'N/A'],
        'ammo_provider' => ['STUDENT', 'SCHOOL_PROVIDED', 'RANGE_PURCHASE', 'N/A'],
        'eye_provider' => ['STUDENT', 'SCHOOL', 'RANGE', 'N/A'],
        'ear_provider' => ['STUDENT', 'SCHOOL', 'RANGE', 'N/A'],
    ];

    public const RSVP = ['confirmed', 'cannot_attend'];

    /** @return array<string, mixed> */
    public static function preferences(string $p = ''): array
    {
        return [
            "{$p}lms_enrollment_id" => ['required', 'integer', 'min:1'],
            "{$p}preferred_date" => ['nullable', 'date_format:Y-m-d'],
            "{$p}alternate_date" => ['nullable', 'date_format:Y-m-d'],
            "{$p}locations" => ['array', 'max:20'],
            "{$p}locations.*" => ['string', 'max:120'],
            // Round 10: the chosen hubs, in the same order as their names.
            "{$p}hubs" => ['array', 'max:20'],
            "{$p}hubs.*" => ['string', 'max:40'],
            "{$p}entered_by" => ['required', 'in:student,staff'],
            "{$p}updated_at" => ['nullable', 'date'],
            "{$p}availability" => ['nullable', 'in:'.implode(',', self::AVAILABILITY)],
            "{$p}gear" => ['nullable', 'array'],
            "{$p}gear.firearm_provider" => ['nullable', 'in:'.implode(',', self::GEAR['firearm_provider'])],
            "{$p}gear.firearm_caliber" => ['nullable', 'string', 'max:40'],
            "{$p}gear.ammo_provider" => ['nullable', 'in:'.implode(',', self::GEAR['ammo_provider'])],
            "{$p}gear.eye_provider" => ['nullable', 'in:'.implode(',', self::GEAR['eye_provider'])],
            "{$p}gear.ear_provider" => ['nullable', 'in:'.implode(',', self::GEAR['ear_provider'])],
            "{$p}notes" => ['nullable', 'string', 'max:500'],
            "{$p}rsvp" => ['nullable', 'array'],
            "{$p}rsvp.status" => ['nullable', 'in:'.implode(',', self::RSVP)],
            "{$p}rsvp.class_date" => ['nullable', 'date_format:Y-m-d'],
            "{$p}rsvp.answered_at" => ['nullable', 'date'],
            "{$p}rsvp.reminder_confirmed_at" => ['nullable', 'date'],
        ];
    }

    /** Only the known fields of one enrollment, in a fixed shape. */
    public static function cleanEnrollment(array $e): array
    {
        return [
            'lms_enrollment_id' => (int) $e['lms_enrollment_id'], 'code' => $e['code'], 'status' => $e['status'],
            'customer_id' => $e['customer_id'] ?? null,
            'company_code' => isset($e['company_code']) ? strtoupper($e['company_code']) : null,
            'student' => ['first_name' => $e['student']['first_name'], 'last_name' => $e['student']['last_name']],
            'course' => ['id' => (int) $e['course']['id'], 'title' => $e['course']['title']],
            'lessons' => array_map(fn ($l) => [
                'lesson_id' => (int) $l['lesson_id'], 'version' => (int) $l['version'], 'title' => $l['title'],
                'template' => $l['template'] ?? null, 'expected_hours' => isset($l['expected_hours']) ? (float) $l['expected_hours'] : null,
                'required_documents' => array_values($l['required_documents'] ?? []),
            ] + (($l['retests_allowed'] ?? []) !== [] ? ['retests_allowed' => array_values(array_map('strtolower', $l['retests_allowed']))] : []) + [
                'items' => array_map(fn ($i) => array_filter([
                    'key' => $i['key'], 'label' => $i['label'], 'kind' => $i['kind'],
                    'required_to_pass' => (bool) ($i['required_to_pass'] ?? false), 'client_visible' => (bool) ($i['client_visible'] ?? false),
                    'max' => $i['max'] ?? null, 'pass_mark' => $i['pass_mark'] ?? null, 'min' => $i['min'] ?? null, 'document_type' => $i['document_type'] ?? null,
                ], fn ($v) => $v !== null), $l['items']),
            ], $e['lessons']),
        ];
    }

    public static function cleanPreferences(array $p): array
    {
        $gear = array_filter([
            'firearm_provider' => $p['gear']['firearm_provider'] ?? null, 'firearm_caliber' => $p['gear']['firearm_caliber'] ?? null,
            'ammo_provider' => $p['gear']['ammo_provider'] ?? null, 'eye_provider' => $p['gear']['eye_provider'] ?? null, 'ear_provider' => $p['gear']['ear_provider'] ?? null,
        ], fn ($v) => $v !== null && $v !== '');
        $rsvp = array_filter([
            'status' => $p['rsvp']['status'] ?? null, 'class_date' => $p['rsvp']['class_date'] ?? null,
            'answered_at' => $p['rsvp']['answered_at'] ?? null, 'reminder_confirmed_at' => $p['rsvp']['reminder_confirmed_at'] ?? null,
        ], fn ($v) => $v !== null);

        return [
            'preferred_date' => $p['preferred_date'] ?? null, 'alternate_date' => $p['alternate_date'] ?? null,
            'locations' => array_values($p['locations'] ?? []), 'hubs' => array_values($p['hubs'] ?? []), 'entered_by' => $p['entered_by'], 'updated_at' => $p['updated_at'] ?? null,
        ] + array_filter([
            'availability' => $p['availability'] ?? null, 'gear' => $gear ?: null,
            'notes' => isset($p['notes']) && trim((string) $p['notes']) !== '' ? trim((string) $p['notes']) : null, 'rsvp' => $rsvp ?: null,
        ], fn ($v) => $v !== null);
    }
}
