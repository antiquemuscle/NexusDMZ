<?php

namespace App\Services\Relay;

use App\Models\AuditEntry;
use App\Models\PracticalEnrollment;
use App\Models\PracticalFile;
use App\Models\PracticalUp;
use App\Models\Satellite;
use App\Models\School;
use App\Support\Signature;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;

/**
 * On the Sun (instructor DMZ stage 6): results and class notices handed up
 * by instructor DMZs, their files fetched by request, kept for NexusLMS to
 * collect (intent/32 decisions 52, 121-125; intent/36 decisions 17-22).
 * NexusLMS's answers go back down to the instructor DMZ on the next push.
 */
class PracticalRelay
{
    public const DISK = 'local';

    public const KINDS = ['result', 'class_set', 'class_cancelled'];

    /** What an instructor DMZ handed up. @return int new items */
    public function collect(Satellite $s, array $up): int
    {
        $new = 0;
        foreach ($up as $item) {
            if (! is_array($item) || ! in_array($item['kind'] ?? null, self::KINDS, true) || ! is_string($item['uid'] ?? null)
                || ! is_string($item['school_uid'] ?? null) || ! is_int($item['lms_enrollment_id'] ?? null) || ! is_array($item['payload'] ?? null)) {
                continue;
            }
            $row = PracticalUp::where('uid', $item['uid'])->first();
            if ($row && $row->satellite_id !== $s->id) {
                continue;
            }
            if (! $row) {
                $row = DB::transaction(fn () => $this->store($s, $item));
                $new++;
            }
            if (! $row->files_complete && (! $row->files_tried_at || $row->files_tried_at->lt(now()->subMinute()))) {
                $this->fetchFiles($s, $row);
            }
        }

        return $new;
    }

    private function store(Satellite $s, array $item): PracticalUp
    {
        $known = PracticalEnrollment::where('school_uid', $item['school_uid'])->where('lms_enrollment_id', $item['lms_enrollment_id'])->exists()
            && ($s->school_uids === null || in_array($item['school_uid'], $s->school_uids, true));
        $files = $item['kind'] === 'result' ? array_values(array_filter((array) ($item['payload']['files'] ?? []), 'is_array')) : [];
        $row = PracticalUp::create(['uid' => $item['uid'], 'satellite_id' => $s->id, 'kind' => $item['kind'], 'school_uid' => $item['school_uid'],
            'lms_enrollment_id' => $item['lms_enrollment_id'], 'payload' => $item['payload'], 'files_complete' => $files === [] || ! $known]
            // Something the Sun never sent to this instructor DMZ: refused at once and never offered to NexusLMS.
            + ($known ? [] : ['delivered_at' => now(), 'answered_at' => $item['kind'] === 'result' ? now() : null,
                'answer' => ['status' => 'refused', 'reason' => 'This enrollment is not one the Sun sent to this instructor DMZ.']]));
        if ($known) {
            foreach ($files as $f) {
                $row->files()->create(['file_id' => (string) $f['file_id'], 'document_type' => (string) $f['document_type'], 'filename' => (string) $f['filename'],
                    'content_type' => (string) $f['content_type'], 'size' => (int) $f['size'], 'sha256' => strtolower((string) $f['sha256'])]);
            }
        }
        AuditEntry::record($known ? 'practical_up_received' : 'practical_up_refused', "practical {$item['school_uid']}/{$item['lms_enrollment_id']}",
            ['uid' => $item['uid'], 'kind' => $item['kind'], 'from' => $s->name], 'the Sun');

        return $row;
    }

    /** Notice, then request: fetch each file not already held here (same SHA-256). */
    public function fetchFiles(Satellite $s, PracticalUp $row): void
    {
        foreach ($row->files()->whereNull('path')->get() as $f) {
            if ($held = PracticalFile::where('sha256', $f->sha256)->whereNotNull('path')->first()) {
                $f->update(['path' => $held->path, 'fetched_at' => now()]);

                continue;
            }
            $path = "/v1/sun/files/{$f->file_id}";
            try {
                $res = Http::withHeaders(Signature::headers($s->key_id, $s->secretValue(), 'GET', $path, ''))->timeout(120)->get(rtrim($s->url, '/').$path);
            } catch (\Throwable) {
                break;
            }
            $body = $res->successful() ? $res->body() : null;
            if ($body === null || strlen($body) !== (int) $f->size || hash('sha256', $body) !== $f->sha256) {
                continue; // tried again next cycle
            }
            $stored = "practical-files/{$f->file_id}";
            Storage::disk(self::DISK)->put($stored, $body);
            $f->update(['path' => $stored, 'fetched_at' => now()]);
        }
        $row->update(['files_tried_at' => now(), 'files_complete' => ! $row->files()->whereNull('path')->exists()]);
    }

    /** Acknowledgements for the next push: items held here with all their files. */
    public function acksFor(Satellite $s): array
    {
        return PracticalUp::with('files')->where('satellite_id', $s->id)->where('files_complete', true)->whereNull('acked_at')->orderBy('id')->limit(500)->get()
            ->map(fn (PracticalUp $u) => ['id' => $u->id, 'uid' => $u->uid, 'files' => $u->files->pluck('file_id')->all()])->all();
    }

    /** NexusLMS's answers for the next push. */
    public function answersFor(Satellite $s): array
    {
        return PracticalUp::where('satellite_id', $s->id)->whereNotNull('answered_at')->whereNull('answer_sent_at')->where('kind', 'result')->orderBy('id')->limit(500)->get()
            ->map(fn (PracticalUp $u) => ['id' => $u->id, 'result_id' => $u->payload['result_id'] ?? null] + array_intersect_key((array) $u->answer, array_flip(['status', 'outcome', 'recorded_at', 'certificate_issued', 'reason'])))
            ->filter(fn ($a) => is_string($a['result_id']))->values()->all();
    }

    /** For NexusLMS (school-signed): what waits for this school. */
    public function inbox(School $school): array
    {
        return PracticalUp::with('files')->where('school_uid', $school->uid)->where('files_complete', true)->whereNull('delivered_at')->orderBy('id')->limit(100)->get()
            ->map(function (PracticalUp $u) {
                $p = $u->payload;
                if ($u->kind === 'result') {
                    $p['files'] = $u->files->map(fn (PracticalFile $f) => ['file_id' => $f->file_id, 'document_type' => $f->document_type, 'filename' => $f->filename,
                        'content_type' => $f->content_type, 'size' => (int) $f->size, 'sha256' => $f->sha256, 'download' => "/v1/practical/files/{$f->file_id}"])->all();
                }
                unset($p['school_uid']);

                return ['uid' => $u->uid, 'kind' => $u->kind, 'lms_enrollment_id' => $u->lms_enrollment_id, 'payload' => $p];
            })->all();
    }

    /** NexusLMS's answers. @return array{accepted: int, unknown: list<string>} */
    public function answer(School $school, array $answers): array
    {
        $accepted = 0;
        $unknown = [];
        foreach ($answers as $a) {
            $u = PracticalUp::where('uid', $a['uid'])->where('school_uid', $school->uid)->first();
            if (! $u) {
                $unknown[] = $a['uid'];

                continue;
            }
            $final = $u->kind === 'result' && $a['status'] !== 'received';
            $u->update(['delivered_at' => $u->delivered_at ?? now()] + ($final ? [
                'answer' => array_filter(['status' => $a['status'], 'outcome' => $a['outcome'] ?? null, 'recorded_at' => $a['recorded_at'] ?? null,
                    'certificate_issued' => (bool) ($a['certificate_issued'] ?? false), 'reason' => $a['reason'] ?? null], fn ($v) => $v !== null),
                'answered_at' => now(), 'answer_sent_at' => null,
            ] : []));
            AuditEntry::record('practical_up_answered', "practical {$school->uid}/{$u->lms_enrollment_id}", ['uid' => $u->uid, 'status' => $a['status']], "school {$school->name}");
            $accepted++;
        }

        return ['accepted' => $accepted, 'unknown' => $unknown];
    }

    public function fileFor(School $school, string $fileId): ?PracticalFile
    {
        return PracticalFile::where('file_id', $fileId)->whereNotNull('path')->whereHas('up', fn ($q) => $q->where('school_uid', $school->uid))->first();
    }
}
