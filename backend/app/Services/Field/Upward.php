<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\FieldFile;
use App\Models\FieldOutbox;
use App\Models\FieldResult;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * On the instructor DMZ (stage 6): what goes up to the Sun. The instructor
 * DMZ never calls the Sun (intent/32 decision 52): results and class
 * notices are handed up in the answer to each push, files are fetched by
 * the Sun (decision 122), and the Sun's acknowledgements and NexusLMS's
 * answers come down on its next push.
 */
class Upward
{
    public const HANDUP = 100;

    /** A result goes up once it is filed (every file here). Idempotent. */
    public static function queueResult(FieldResult $r): void
    {
        if (FieldOutbox::where('field_result_id', $r->id)->exists()) {
            return;
        }
        $r->loadMissing(['files', 'claim.enrollment']);
        $p = $r->claim->enrollment;
        FieldOutbox::create(['kind' => 'result', 'field_result_id' => $r->id, 'practical_enrollment_id' => $p->id, 'payload' => [
            'school_uid' => $p->school_uid, 'lms_enrollment_id' => $p->lms_enrollment_id,
            'result_id' => $r->uid, 'kind' => $r->kind, 'corrects' => $r->corrects, 'reason' => $r->reason,
            'lesson_id' => $r->lesson_id, 'version' => $r->version, 'attempt' => $r->attempt,
            'assessed_at' => $r->assessed_at?->toIso8601ZuluString(), 'values' => (object) ($r->values ?? []), 'grade' => $r->grade,
            'safety_dismissal' => $r->safety_dismissal, 'items_missing' => $r->items_missing ?? [], 'mismatches' => $r->mismatches ?? [],
            'instructor' => ['name' => $r->instructor_name, 'licence' => $r->instructor_licence],
            'files' => $r->files->map(fn (FieldFile $f) => ['file_id' => $f->uid, 'file_ref' => $f->file_ref, 'document_type' => $f->document_type,
                'filename' => $f->filename, 'content_type' => $f->content_type, 'size' => (int) $f->size, 'sha256' => $f->sha256])->values()->all(),
        ]]);
    }

    /** What the answer to a push hands up. */
    public function handup(): array
    {
        return FieldOutbox::with('enrollment')->whereNull('sent_at')->orderBy('id')->limit(self::HANDUP)->get()
            ->map(fn (FieldOutbox $o) => ['uid' => $o->uid, 'kind' => $o->kind, 'school_uid' => $o->payload['school_uid'],
                'lms_enrollment_id' => (int) $o->payload['lms_enrollment_id'], 'code' => $o->enrollment?->code,
                'payload' => $o->payload, 'created_at' => $o->created_at->toIso8601ZuluString()])->all();
    }

    /** The Sun has these, with the files it names: stop handing them up and delete our copies. */
    public function acks(array $acks): int
    {
        $n = 0;
        foreach ($acks as $a) {
            $o = FieldOutbox::where('uid', $a['uid'])->whereNull('sent_at')->first();
            if (! $o) {
                continue;
            }
            DB::transaction(function () use ($o, $a) {
                $o->update(['sent_at' => now()]);
                if ($o->field_result_id) {
                    FieldResult::where('id', $o->field_result_id)->where('status', 'filed')->update(['status' => 'at_sun']);
                }
                $files = FieldFile::whereIn('uid', $a['files'] ?? [])->whereNotNull('path')->get();
                FieldFile::whereIn('id', $files->pluck('id'))->update(['sun_confirmed_at' => now()]);
                foreach ($files->pluck('path')->unique() as $path) {
                    // A file shared by two results (same SHA-256) stays until the Sun has confirmed every one.
                    if (! FieldFile::where('path', $path)->whereNull('sun_confirmed_at')->exists()) {
                        Storage::disk(Results::DISK)->delete($path);
                    }
                }
            });
            $n++;
        }

        return $n;
    }

    /** NexusLMS's answers on results, carried down by the Sun. */
    public function answers(array $answers): int
    {
        $n = 0;
        foreach ($answers as $a) {
            $r = FieldResult::with('claim.enrollment')->where('uid', $a['result_id'])->first();
            if (! $r) {
                continue;
            }
            $r->update([
                'status' => $a['status'], 'outcome' => $a['outcome'] ?? null, 'refusal_reason' => $a['reason'] ?? null,
                'recorded_at' => $a['recorded_at'] ?? null, 'certificate_issued' => (bool) ($a['certificate_issued'] ?? false),
            ]);
            AuditEntry::record('result_answered', "practical {$r->claim->enrollment->code}", ['result' => $r->uid, 'status' => $a['status'], 'outcome' => $a['outcome'] ?? null], 'the Sun');
            $n++;
        }

        return $n;
    }

    /** A file the Sun fetches (notice, then request). */
    public function file(string $fileId): ?FieldFile
    {
        return FieldFile::where('uid', $fileId)->whereNotNull('path')->whereNull('sun_confirmed_at')->first();
    }
}
