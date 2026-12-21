<?php

namespace App\Services\Relay;

use App\Models\AuditEntry;
use App\Models\Certificate;
use App\Models\Satellite;
use App\Models\School;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Certificates' redacted copies for LEXaiNOVA consoles (NexusLMS intent/37
 * R7, user 2026-12-15). Consoles never call the Sun (decision 42), so the
 * Sun pushes each redacted copy NexusLMS delivered down to the cluster
 * satellites that may see its student, as kind "certificate_file", right
 * after the certificate's notice went down in the feed. A satellite keeps
 * the file only when it matches its size and SHA-256, and its consoles see
 * it with the certificate (docs/api/console.md "Certificates"). Only the
 * redacted copy is ever here; the official one stays in NexusLMS.
 */
class CertificateFiles
{
    public const DISK = 'local';

    /** Raw bytes of files in one push batch (base64 adds a third; satellites take 20 MB). */
    public const BATCH_BYTES = 10 * 1024 * 1024;

    public const BATCH = 20;

    /**
     * On the Sun: the next files for this cluster satellite, by position.
     *
     * @param  callable(?string): bool  $companyAllows  the push's company filter, by DMZ student ID
     * @return array{0: list<array>, 1: ?int} the items, and the last position read (null: none)
     */
    public static function items(Satellite $satellite, callable $companyAllows): array
    {
        $rows = DB::table('certificates')->join('schools', 'schools.id', '=', 'certificates.school_id')->join('people', 'people.id', '=', 'certificates.person_id')
            ->whereNotNull('certificates.file_push_seq')->where('certificates.file_push_seq', '>', (int) $satellite->certificate_file_cursor)
            ->orderBy('certificates.file_push_seq')->limit(self::BATCH)
            ->get(['certificates.*', 'schools.uid as school_uid', 'schools.name as school_name', 'people.dmz_id']);
        if ($rows->isEmpty()) {
            return [[], null];
        }
        $items = [];
        $bytes = 0;
        $last = null;
        foreach ($rows as $c) {
            if ($items !== [] && $bytes + (int) $c->redacted_size > self::BATCH_BYTES) {
                break; // the rest on the next batch
            }
            $last = (int) $c->file_push_seq;
            if ($satellite->school_uids !== null && ! in_array($c->school_uid, $satellite->school_uids, true)) {
                continue;
            }
            if (! $companyAllows($c->dmz_id) || ! $c->file_path || ! Storage::disk(self::DISK)->exists($c->file_path)) {
                continue;
            }
            $items[] = [
                'kind' => 'certificate_file',
                'school' => ['uid' => $c->school_uid, 'name' => $c->school_name],
                'dmz_student_id' => $c->dmz_id,
                'lms_certificate_id' => (int) $c->lms_certificate_id,
                'lms_enrollment_id' => $c->lms_enrollment_id === null ? null : (int) $c->lms_enrollment_id,
                'version' => (int) $c->file_version,
                'size' => (int) $c->redacted_size,
                'sha256' => $c->redacted_sha256,
                'content_b64' => base64_encode((string) Storage::disk(self::DISK)->get($c->file_path)),
            ];
            $bytes += (int) $c->redacted_size;
        }

        return [$items, $last];
    }

    /** On a cluster satellite: keep the file. Throws on one that doesn't match (the batch is refused and sent again). */
    public static function fromSun(array $item, School $school): void
    {
        $body = base64_decode((string) ($item['content_b64'] ?? ''), true);
        if ($body === false || strlen($body) !== (int) $item['size'] || ! hash_equals(strtolower((string) $item['sha256']), hash('sha256', $body))) {
            throw new RuntimeException("certificate_file {$item['lms_certificate_id']}: the file does not match its size or SHA-256");
        }
        $cert = Certificate::firstOrNew(['school_id' => $school->id, 'lms_certificate_id' => (int) $item['lms_certificate_id']]);
        if (! $cert->exists) {
            // The notice is projected after its batch: the row is made here, and the notice fills it in.
            $personId = DB::table('people')->where('dmz_id', $item['dmz_student_id'] ?? '')->value('id');
            if (! $personId) {
                return; // not a student this satellite knows (purged since)
            }
            $cert->fill(['person_id' => $personId, 'lms_enrollment_id' => $item['lms_enrollment_id'] ?? null]);
        }
        if ($cert->file_version === (int) $item['version'] && $cert->file_path && Storage::disk(self::DISK)->exists($cert->file_path)) {
            return;
        }
        $path = "certificates/{$school->id}/{$item['lms_certificate_id']}-v{$item['version']}-redacted.pdf";
        Storage::disk(self::DISK)->put($path, $body);
        $cert->forceFill([
            'file_path' => $path, 'file_version' => (int) $item['version'], 'file_received_at' => now(),
            'redacted_sha256' => strtolower((string) $item['sha256']), 'redacted_size' => (int) $item['size'],
        ])->save();
    }

    /** A purged student's redacted copies, Sun or satellite (their certificate rows go with the person). @return int files deleted */
    public static function purge(int $personId): int
    {
        $n = 0;
        foreach (Certificate::where('person_id', $personId)->whereNotNull('file_path')->get() as $c) {
            Storage::disk(self::DISK)->delete($c->file_path);
            $c->forceFill(['file_path' => null])->save();
            $n++;
        }

        return $n;
    }

    /**
     * A certificate withdrawn from the DMZs (NexusLMS, 2026-12-21: the
     * school's certificates are issued outside NexusLMS): its row and its
     * redacted copy are deleted, in the audit log. @return bool whether there was one
     */
    public static function withdraw(int $schoolId, int $lmsCertificateId): bool
    {
        $cert = Certificate::where('school_id', $schoolId)->where('lms_certificate_id', $lmsCertificateId)->first();
        if (! $cert) {
            return false;
        }
        if ($cert->file_path) {
            Storage::disk(self::DISK)->delete($cert->file_path);
        }
        $cert->delete();
        AuditEntry::record('certificate_withdrawn', "certificate {$lmsCertificateId} (school {$schoolId})", ['number' => $cert->number, 'had_file' => (bool) $cert->file_path], 'nexuslms');

        return true;
    }

    /** A console downloaded one: in the audit log. */
    public static function fileServed(string $console, object $cert): void
    {
        AuditEntry::record('certificate_file_served', "certificate {$cert->lms_certificate_id} (school {$cert->school_id})", ['version' => $cert->file_version, 'console' => $console], $console);
    }
}
