<?php

namespace App\Services\Relay;

use App\Models\AuditEntry;
use App\Models\PracticalEnrollment;
use App\Models\PracticalFile;
use App\Models\PracticalRecord;
use App\Models\PracticalRecordFile;
use App\Models\PracticalUp;
use App\Models\Satellite;
use App\Models\School;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use RuntimeException;

/**
 * Practical results for LEXaiNOVA consoles (user, 2026-12-13). Consoles
 * never call the Sun (intent/32 decision 42), so the Sun pushes each result
 * a field app sent, with its files (the TR-001 PDF, a target photo, signed
 * releases) and its timeline, down to the cluster satellites that serve the
 * school, as kind "practical_result"; NexusLMS's answer follows the same
 * way. A satellite keeps the latest state per result and serves it on the
 * console API (docs/api/console.md "Practical results").
 */
class PracticalRecords
{
    public const DISK = 'local';

    /** Raw bytes of files in one push batch (base64 adds a third; satellites take 20 MB). */
    public const BATCH_BYTES = 10 * 1024 * 1024;

    /** A file larger than this stays at the Sun; the record says so. */
    public const MAX_FILE_BYTES = 12 * 1024 * 1024;

    public const BATCH = 20;

    /**
     * On the Sun: the next results for this cluster satellite, by position.
     *
     * @param  callable(?string): bool  $companyAllows  the push's company filter, by DMZ student ID
     * @return array{0: list<array>, 1: ?int} the items, and the last position read (null: none)
     */
    public static function items(Satellite $satellite, callable $companyAllows): array
    {
        $rows = PracticalUp::with('files')->where('kind', 'result')->whereNotNull('push_seq')->where('push_seq', '>', (int) ($satellite->practical_result_cursor ?? 0))
            ->orderBy('push_seq')->limit(self::BATCH)->get();
        if ($rows->isEmpty()) {
            return [[], null];
        }
        $items = [];
        $bytes = 0;
        $last = null;
        foreach ($rows as $u) {
            $size = (int) $u->files->sum(fn (PracticalFile $f) => $f->size <= self::MAX_FILE_BYTES ? $f->size : 0);
            if ($items !== [] && $bytes + $size > self::BATCH_BYTES) {
                break; // the rest on the next batch
            }
            $last = (int) $u->push_seq;
            if ($satellite->school_uids !== null && ! in_array($u->school_uid, $satellite->school_uids, true)) {
                continue;
            }
            $dmzId = DB::table('enrollments')->join('schools', 'schools.id', '=', 'enrollments.school_id')->join('people', 'people.id', '=', 'enrollments.person_id')
                ->where('schools.uid', $u->school_uid)->where('enrollments.lms_enrollment_id', $u->lms_enrollment_id)->value('people.dmz_id');
            if (! $companyAllows($dmzId)) {
                continue;
            }
            $items[] = self::item($u);
            $bytes += $size;
        }

        return [$items, $last];
    }

    /** On the Sun: one result as pushed down. */
    public static function item(PracticalUp $u): array
    {
        $p = $u->payload;
        $pe = PracticalEnrollment::where('school_uid', $u->school_uid)->where('lms_enrollment_id', $u->lms_enrollment_id)->first();
        $lesson = collect($pe?->lessons ?? [])->firstWhere('lesson_id', (int) ($p['lesson_id'] ?? 0)) ?? collect($pe?->lessons ?? [])->firstWhere('id', (int) ($p['lesson_id'] ?? 0));
        $school = School::where('uid', $u->school_uid)->first();

        return [
            'kind' => 'practical_result',
            'school' => ['uid' => $u->school_uid, 'name' => $school?->name ?? $pe?->school_name ?? $u->school_uid],
            'result_id' => (string) $p['result_id'],
            'lms_enrollment_id' => (int) $u->lms_enrollment_id,
            'course' => $pe?->course ? ['id' => $pe->course['id'] ?? null, 'title' => $pe->course['title'] ?? null] : null,
            'lesson' => ['id' => (int) ($p['lesson_id'] ?? 0), 'title' => $lesson['title'] ?? null, 'version' => (int) ($p['version'] ?? 1), 'attempt' => (int) ($p['attempt'] ?? 1)],
            'result_kind' => $p['kind'] ?? 'attempt', 'corrects' => $p['corrects'] ?? null, 'reason' => $p['reason'] ?? null,
            'assessed_at' => $p['assessed_at'] ?? null, 'grade' => (string) ($p['grade'] ?? ''), 'safety_dismissal' => (bool) ($p['safety_dismissal'] ?? false),
            'values' => (object) ($p['values'] ?? []), 'items_missing' => $p['items_missing'] ?? [], 'mismatches' => $p['mismatches'] ?? [],
            'instructor' => $p['instructor'] ?? null,
            'timeline' => PracticalRelay::timeline($u),
            'answer' => $u->answer ? array_intersect_key((array) $u->answer, array_flip(['status', 'outcome', 'recorded_at', 'certificate_issued', 'reason'])) : null,
            'files' => $u->files->map(fn (PracticalFile $f) => [
                'file_id' => $f->file_id, 'document_type' => $f->document_type, 'filename' => $f->filename, 'content_type' => $f->content_type,
                'size' => (int) $f->size, 'sha256' => $f->sha256,
                'content_b64' => $f->path && $f->size <= self::MAX_FILE_BYTES ? base64_encode((string) Storage::disk(self::DISK)->get($f->path)) : null,
            ])->values()->all(),
        ];
    }

    /** On a cluster satellite: keep the newest state of a result and its files. Throws on a file that doesn't match (the batch is refused). */
    public static function fromSun(array $item, School $school): void
    {
        $record = PracticalRecord::firstOrNew(['uid' => $item['result_id']]);
        $record->fill([
            'school_id' => $school->id, 'lms_enrollment_id' => (int) $item['lms_enrollment_id'], 'lesson_id' => (int) ($item['lesson']['id'] ?? 0),
            'grade' => (string) $item['grade'], 'safety_dismissal' => (bool) ($item['safety_dismissal'] ?? false),
            'assessed_at' => isset($item['assessed_at']) ? Carbon::parse($item['assessed_at']) : null,
            'status' => $item['answer']['status'] ?? null, 'outcome' => $item['answer']['outcome'] ?? null,
            'data' => array_intersect_key($item, array_flip(['course', 'lesson', 'result_kind', 'corrects', 'reason', 'values', 'items_missing', 'mismatches', 'instructor', 'timeline', 'answer'])),
        ])->save();
        foreach ((array) ($item['files'] ?? []) as $f) {
            $file = PracticalRecordFile::firstOrNew(['practical_record_id' => $record->id, 'file_id' => (string) $f['file_id']]);
            if ($file->exists && $file->path) {
                continue;
            }
            $path = null;
            if (is_string($f['content_b64'] ?? null)) {
                $body = base64_decode($f['content_b64'], true);
                if ($body === false || strlen($body) !== (int) $f['size'] || hash('sha256', $body) !== strtolower((string) $f['sha256'])) {
                    throw new RuntimeException("practical_result {$item['result_id']}: file {$f['file_id']} does not match its size or SHA-256");
                }
                $path = "practical-records/{$f['file_id']}";
                Storage::disk(self::DISK)->put($path, $body);
            }
            $file->fill(['document_type' => (string) $f['document_type'], 'filename' => (string) $f['filename'], 'content_type' => (string) $f['content_type'],
                'size' => (int) $f['size'], 'sha256' => strtolower((string) $f['sha256']), 'path' => $path])->save();
        }
    }

    /** As a console sees a record. */
    public static function present(object $r, iterable $files, bool $full): array
    {
        $data = is_string($r->data) ? json_decode($r->data, true) : (array) $r->data;
        $out = [
            'result_id' => $r->uid, 'school' => $r->school_uid, 'lms_enrollment_id' => (int) $r->lms_enrollment_id, 'dmz_student_id' => $r->dmz_id ?? null,
            'course' => $data['course'] ?? null, 'lesson' => $data['lesson'] ?? null, 'kind' => $data['result_kind'] ?? 'attempt', 'corrects' => $data['corrects'] ?? null,
            'grade' => $r->grade, 'safety_dismissal' => (bool) $r->safety_dismissal,
            'assessed_at' => $r->assessed_at ? Carbon::parse($r->assessed_at)->utc()->toIso8601ZuluString() : null,
            'status' => $r->status, 'outcome' => $r->outcome, 'instructor' => $data['instructor'] ?? null,
            'items_missing' => $data['items_missing'] ?? [], 'mismatches' => $data['mismatches'] ?? [],
            'files' => collect($files)->map(fn ($f) => ['file_id' => $f->file_id, 'document_type' => $f->document_type, 'filename' => $f->filename,
                'content_type' => $f->content_type, 'size' => (int) $f->size, 'sha256' => $f->sha256, 'available' => $f->path !== null,
                'download' => $f->path !== null ? "/v1/console/practical-results/{$r->uid}/files/{$f->file_id}" : null])->values()->all(),
            'updated_at' => $r->updated_at ? Carbon::parse($r->updated_at)->utc()->toIso8601ZuluString() : null,
        ];

        return $full ? $out + ['values' => $data['values'] ?? (object) [], 'reason' => $data['reason'] ?? null, 'answer' => $data['answer'] ?? null, 'timeline' => $data['timeline'] ?? []] : $out;
    }

    /**
     * A purge (decision 27): the person's practical records and files on a
     * satellite, and on the Sun what instructor DMZs handed up for them.
     *
     * @return int records removed
     */
    public static function purge(int $personId): int
    {
        $enrollments = DB::table('enrollments')->join('schools', 'schools.id', '=', 'enrollments.school_id')->where('enrollments.person_id', $personId)
            ->get(['enrollments.school_id', 'schools.uid as school_uid', 'enrollments.lms_enrollment_id']);
        $n = 0;
        foreach ($enrollments as $e) {
            foreach (PracticalRecord::with('files')->where('school_id', $e->school_id)->where('lms_enrollment_id', $e->lms_enrollment_id)->get() as $r) {
                foreach ($r->files as $f) {
                    $f->path && Storage::disk(self::DISK)->delete($f->path);
                }
                $r->delete();
                $n++;
            }
            foreach (PracticalUp::with('files')->where('school_uid', $e->school_uid)->where('lms_enrollment_id', $e->lms_enrollment_id)->get() as $u) {
                foreach ($u->files as $f) {
                    if ($f->path && ! PracticalFile::where('path', $f->path)->where('id', '!=', $f->id)->exists()) {
                        Storage::disk(PracticalRelay::DISK)->delete($f->path);
                    }
                }
                $u->delete();
                $n++;
            }
        }

        return $n;
    }

    /** Audit a console's file request. */
    public static function fileServed(string $console, PracticalRecordFile $f, string $resultId): void
    {
        AuditEntry::record('console_practical_file', "practical {$resultId}", ['file' => $f->file_id, 'document_type' => $f->document_type, 'size' => (int) $f->size], "console {$console}");
    }
}
