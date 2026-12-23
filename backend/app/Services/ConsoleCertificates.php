<?php

namespace App\Services;

use App\Http\Controllers\Console\ReadController;
use App\Models\EnrollmentRequest;
use App\Models\Person;
use App\Models\SchoolStudent;
use App\Services\Enroll\Catalogs;

/**
 * Certificates issued by the instructor in the Command Center (NexusLMS
 * intent/50, user 2026-12-23): the console uploads the finished PDF for a
 * NexusLMS enrollment, with a redacted copy (no SSN, license number or date
 * of birth) for consoles and portals. It travels like a change order: one
 * request, handed up to the Sun, collected by NexusLMS on its cycle, and
 * answered attached or refused. Both PDFs travel with the request's
 * sensitive values (encrypted here, deleted once NexusLMS has them), never
 * in its lines; the redacted copy comes back down the way NexusLMS's
 * certificates always have (certificate.changed and its file).
 */
class ConsoleCertificates
{
    public const KIND = 'certificates';

    /** Each PDF, decoded (the forms are far smaller; base64 of both stays under the 20 MB body limit). */
    public const MAX_BYTES = 5 * 1024 * 1024;

    public function __construct(private StudentRequests $requests) {}

    /**
     * POST /v1/console/enrollments/{lms_enrollment_id}/certificates.
     *
     * @return array{0: int, 1: array}
     */
    public function upload(ConsoleAccess $access, int $lmsEnrollmentId, array $body): array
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
        if ($e->status === 'cancelled') {
            return [422, ['error' => 'enrollment_cancelled', 'message' => 'This enrollment was removed; a certificate can\'t be attached to it.']];
        }
        // U4: the certificate follows its order. A RETAIL enrollment (no EAN) takes none or "RETAIL".
        $ean = mb_strtoupper(trim((string) ($body['ean'] ?? '')));
        $theirs = mb_strtoupper((string) ($e->ean ?? ''));
        if ($theirs === '' ? ! in_array($ean, ['', 'RETAIL'], true) : $ean !== $theirs) {
            return [422, ['error' => 'ean_mismatch', 'ean' => $body['ean'] ?? null, 'message' => 'The EAN is not this enrollment\'s.']];
        }
        if (filled($body['dmz_student_id'] ?? null) && $body['dmz_student_id'] !== $e->dmz_id) {
            return [422, ['error' => 'student_mismatch', 'message' => 'This enrollment is not this student\'s.']];
        }
        $files = [];
        foreach (['pdf' => 'sha256', 'redacted_pdf' => 'redacted_sha256'] as $name => $hashKey) {
            $bytes = base64_decode((string) $body[$name.'_base64'], true);
            if ($bytes === false || $bytes === '') {
                return [422, ['error' => 'invalid_base64', 'field' => $name.'_base64', 'message' => 'Not valid base64.']];
            }
            if (strlen($bytes) > self::MAX_BYTES) {
                return [413, ['error' => 'too_large', 'field' => $name.'_base64', 'message' => 'Each PDF may be at most 5 MB.']];
            }
            if (! str_starts_with($bytes, '%PDF-')) {
                return [422, ['error' => 'not_a_pdf', 'field' => $name.'_base64', 'message' => 'The file is not a PDF.']];
            }
            if (! hash_equals(mb_strtolower((string) $body[$hashKey]), hash('sha256', $bytes))) {
                return [422, ['error' => 'sha256_mismatch', 'field' => $hashKey, 'message' => 'The SHA-256 does not match the decoded file.']];
            }
            $files[$name] = [$bytes, strlen($bytes)];
        }
        $serial = (string) $body['issuance_serial'];
        // A serial names one certificate at one school, whichever console sends it.
        $taken = EnrollmentRequest::where('kind', self::KIND)->where('order_id', $serial)->where('console_id', '!=', $access->console->id)->get()
            ->contains(fn ($r) => ($r->lines[0]['school_id'] ?? null) === $e->school_uid);
        if ($taken) {
            return [409, ['error' => 'serial_taken', 'message' => 'Another console already sent a certificate with this issuance serial.']];
        }
        $login = SchoolStudent::where('person_id', $e->person_id)->where('school_id', $e->school_id)->first();
        $line = array_filter([
            'school_id' => $e->school_uid, 'type' => 'certificate_upload', 'lms_enrollment_id' => (int) $e->lms_enrollment_id,
            'lms_user_id' => $login ? (int) $login->lms_user_id : null, 'dmz_enrollment_id' => (int) $e->id,
            'course_code' => $e->course_code, 'company_id' => $e->company_id ?? Catalogs::RETAIL, 'ean' => $e->ean,
            'issuance_serial' => $serial, 'supersedes' => $body['supersedes'] ?? null,
            'course_sku' => $body['course_sku'] ?? null, 'completion_date' => $body['completion_date'] ?? null,
            'filename' => $body['filename'], 'content_type' => 'application/pdf',
            'sha256' => hash('sha256', $files['pdf'][0]), 'size' => $files['pdf'][1],
            'redacted_sha256' => hash('sha256', $files['redacted_pdf'][0]), 'redacted_size' => $files['redacted_pdf'][1],
        ], fn ($v) => $v !== null);
        $sensitive = [0 => ['pdf_base64' => base64_encode($files['pdf'][0]), 'redacted_pdf_base64' => base64_encode($files['redacted_pdf'][0])]];

        return $this->requests->send($access, Person::find($e->person_id), [
            'request_id' => $serial, 'reason' => 'Certificate '.$serial.' issued by the instructor', 'reason_category' => 'other',
        ], [$line], 'certificate_upload_sent', self::KIND, $sensitive);
    }
}
