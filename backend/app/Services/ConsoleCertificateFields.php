<?php

namespace App\Services;

use App\Http\Controllers\Console\ReadController;
use App\Models\AuditEntry;
use App\Models\EnrollmentRequest;
use App\Models\InboxItem;
use App\Models\Person;
use App\Models\SchoolStudent;
use App\Services\Enroll\Catalogs;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The statutory fields for a Command Center certificate (Henry's request,
 * user 2026-12-26). The console asks for a completed enrollment's fields;
 * the request travels like a certificate upload (handed up to the Sun,
 * collected by NexusLMS on its cycle). NexusLMS checks the student's
 * profile and either releases only the fields that certificate needs
 * (last four or six of the SSN, never all nine) or answers
 * blocked_profile_qc with the flags. Released values are kept encrypted,
 * never in the request's results, and deleted the first time the console
 * reads them or five minutes after they arrive, whichever comes first.
 *
 * Also the profile correction request: NexusLMS emails the student, shows
 * them what to fix and holds their certificate fields until they have
 * corrected and confirmed their details again.
 */
class ConsoleCertificateFields
{
    public const KIND = 'certificate_fields';

    public const TTL_MINUTES = 5;

    /** What a console may ask for; legal_name is the four name parts. */
    public const FIELDS = ['legal_name', 'legal_first_name', 'legal_middle_name', 'legal_last_name', 'legal_suffix', 'ssn_last4', 'ssn_last6', 'dl_number', 'dl_state', 'dob'];

    public function __construct(private StudentRequests $requests) {}

    /**
     * POST /v1/console/enrollments/{lms_enrollment_id}/certificate-fields.
     *
     * @return array{0: int, 1: array}
     */
    public function request(ConsoleAccess $access, int $lmsEnrollmentId, array $body): array
    {
        $q = ReadController::enrollmentQuery($access)->where('enrollments.lms_enrollment_id', $lmsEnrollmentId);
        if (filled($body['school'] ?? null)) {
            $q->where('schools.uid', $body['school']);
        }
        $found = $q->orderBy('enrollments.id')->get();
        if ($found->isEmpty()) {
            return [404, ['error' => 'not_found', 'message' => 'No enrollment with this id that this console may see.']];
        }
        if ($found->count() > 1) {
            return [409, ['error' => 'ambiguous_enrollment', 'schools' => $found->pluck('school_uid')->values()->all(), 'message' => 'Two schools have an enrollment with this id: name the school (its id from the enrollment).']];
        }
        $e = $found->first();
        if ($e->status !== 'completed') {
            return [409, ['error' => 'not_completed', 'status' => $e->status, 'message' => 'Certificate fields are released only for a completed enrollment.']];
        }
        $serial = (string) $body['issuance_serial'];
        $login = SchoolStudent::where('person_id', $e->person_id)->where('school_id', $e->school_id)->first();
        $requested = array_values(array_unique(array_map('strval', $body['requested_fields'] ?? [])));
        $line = array_filter([
            'school_id' => $e->school_uid, 'type' => 'certificate_fields', 'lms_enrollment_id' => (int) $e->lms_enrollment_id,
            'lms_user_id' => $login ? (int) $login->lms_user_id : null, 'dmz_enrollment_id' => (int) $e->id,
            'course_code' => $e->course_code, 'company_id' => $e->company_id ?? Catalogs::RETAIL, 'ean' => $e->ean,
            'issuance_serial' => $serial, 'course_sku' => $body['course_sku'] ?? null,
            'requested_fields' => $requested === [] ? null : $requested,
        ], fn ($v) => $v !== null);

        // Every request is its own fetch (single use): never answered from an earlier one.
        return $this->requests->send($access, Person::find($e->person_id), [
            'request_id' => $serial.'.'.Str::lower((string) Str::ulid()), 'reason' => 'Certificate fields for '.$serial, 'reason_category' => 'other',
        ], [$line], 'certificate_fields_requested', self::KIND, [], 'cf_');
    }

    /**
     * POST /v1/console/students/{id}/request-profile-correction: one line per
     * login of the student at a school in the console's scope.
     *
     * @return array{0: int, 1: array}
     */
    public function correction(ConsoleAccess $access, Person $person, array $body): array
    {
        $everySchool = $access->scopes->contains(fn ($s) => $s->school_id === null);
        $schools = $access->scopes->pluck('school_id')->filter()->map(fn ($id) => (int) $id)->all();
        $note = filled($body['note'] ?? null) ? mb_substr(trim((string) $body['note']), 0, 500) : null;
        $lines = SchoolStudent::with('school')->where('person_id', $person->id)->orderBy('school_id')->get()
            ->filter(fn (SchoolStudent $l) => $everySchool || in_array((int) $l->school_id, $schools, true))
            ->map(fn (SchoolStudent $l) => array_filter(['school_id' => $l->school->uid, 'type' => 'profile_correction', 'lms_user_id' => (int) $l->lms_user_id, 'note' => $note], fn ($v) => $v !== null))
            ->values()->all();

        return $this->requests->send($access, $person, [
            'request_id' => $body['request_id'] ?? 'pc.'.Str::lower((string) Str::ulid()),
            'reason' => $body['reason'] ?? 'Profile correction requested',
            'reason_category' => $body['reason_category'] ?? 'other',
        ], $lines, 'profile_correction_sent');
    }

    /**
     * GET /v1/console/certificate-fields/{receipt}: pending, then ready with
     * the fields (once: they are deleted as they are read), blocked by the
     * profile check, refused, picked_up or expired.
     *
     * @return array{0: int, 1: array}
     */
    public function pickup(ConsoleAccess $access, string $receipt): array
    {
        return DB::transaction(function () use ($access, $receipt) {
            $r = EnrollmentRequest::where('console_id', $access->console->id)->where('kind', self::KIND)->where('receipt', $receipt)->lockForUpdate()->first();
            if (! $r) {
                return [404, ['error' => 'not_found']];
            }
            self::expireRequest($r);
            $line = $r->lines[0] ?? [];
            $result = collect($r->results ?? [])->firstWhere('index', $line['index'] ?? 0) ?? ['status' => 'accepted'];
            $status = match (true) {
                $r->released_end !== null => $r->released_end,
                ($result['status'] ?? '') === 'ready' && $r->released === null => 'pending', // the values are on their way down
                in_array($result['status'] ?? '', ['ready', 'blocked_profile_qc', 'refused'], true) => $result['status'],
                default => 'pending',
            };
            $out = [
                'receipt' => $r->receipt, 'status' => $status, 'request_status' => $r->status,
                'issuance_serial' => $line['issuance_serial'] ?? null, 'lms_enrollment_id' => $line['lms_enrollment_id'] ?? null,
                'school' => $line['school_id'] ?? null, 'course_sku' => $result['course_sku'] ?? $line['course_sku'] ?? null,
                'requested_by' => $r->requested_by, 'created_at' => $r->created_at?->toIso8601ZuluString(),
                'expires_at' => $r->released_at?->copy()->addMinutes(self::TTL_MINUTES)->toIso8601ZuluString(),
            ];
            $res = ['status' => $status];
            if (in_array($status, ['ready', 'blocked_profile_qc'], true)) {
                $res += ['profile_qc_ok' => $status === 'ready', 'profile_qc_flags' => $result['profile_qc_flags'] ?? [], 'profile_qc_warnings' => $result['profile_qc_warnings'] ?? []];
            }
            if ($status === 'refused') {
                $res += array_intersect_key($result, array_flip(['code', 'message']));
            }
            if ($status === 'ready') {
                // Strings, "" for an empty one (a blank suffix arrives as null).
                $fields = array_map(fn ($v) => is_scalar($v) ? (string) $v : '', (array) ($r->releasedValues()[(string) ($line['index'] ?? 0)] ?? []));
                $res += ['fields_released' => array_keys($fields), 'fields' => (object) $fields];
                $r->forceFill(['released' => null, 'released_end' => 'picked_up', 'released_end_at' => now()])->save();
                AuditEntry::record('certificate_fields_picked_up', "request {$r->receipt}", [
                    'issuance_serial' => $out['issuance_serial'], 'lms_enrollment_id' => $out['lms_enrollment_id'], 'fields' => array_keys($fields),
                ], "console {$access->console->name} for ".($access->rule?->user ?? $r->requested_by));
            }
            if ($status === 'picked_up' || $status === 'expired') {
                $res['message'] = $status === 'picked_up'
                    ? 'The fields were read once and deleted. Ask again for a new copy.'
                    : 'The fields were not read within '.self::TTL_MINUTES.' minutes and were deleted. Ask again.';
            }

            return [200, $out + ['result' => $res]];
        });
    }

    /** Values released and kept here: stored encrypted (never in the results), and only once. */
    public static function keep(EnrollmentRequest $r, array $released): void
    {
        if ($released === [] || $r->released !== null || $r->released_end !== null) {
            return;
        }
        $r->forceFill(['released' => Crypt::encryptString(json_encode($released)), 'released_at' => now()])->save();
    }

    /** Released values past their five minutes, deleted (scheduled every minute; also when read). */
    public static function expire(): int
    {
        $cut = now()->subMinutes(self::TTL_MINUTES);
        $n = EnrollmentRequest::whereNotNull('released')->where('released_at', '<', $cut)
            ->update(['released' => null, 'released_end' => 'expired', 'released_end_at' => now()]);
        InboxItem::whereNotNull('released')->where('released_at', '<', $cut)->update(['released' => null]);

        return $n;
    }

    private static function expireRequest(EnrollmentRequest $r): void
    {
        if ($r->released !== null && $r->released_at && $r->released_at->lt(now()->subMinutes(self::TTL_MINUTES))) {
            $r->forceFill(['released' => null, 'released_end' => 'expired', 'released_end_at' => now()])->save();
        }
    }
}
