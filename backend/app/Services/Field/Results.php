<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\FieldClaim;
use App\Models\FieldFile;
use App\Models\FieldResult;
use App\Models\FieldSession;
use App\Models\Instructor;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Results from field apps (API 4.5-4.7). The kiosk grades; the DMZ checks
 * each value against the lesson's items, notes required items still
 * missing and values that don't agree with the grade (decision 23), and
 * asks for the files it doesn't already hold.
 */
class Results
{
    public const BATCH = 50;

    public const DISK = 'local';

    /** @return array{0: int, 1: array} HTTP status and the answer for one result */
    public function receive(Instructor $i, array $r, ?FieldSession $session = null): array
    {
        $hash = hash('sha256', json_encode($r));
        $existing = FieldResult::where('uid', $r['result_id'])->first();
        if ($existing) {
            if ($existing->instructor_id !== $i->id || $existing->body_hash !== $hash) {
                return [409, ['result_id' => $r['result_id'], 'error' => 'result_conflict']];
            }

            return [200, $this->answer($existing)]; // the same result again: harmless
        }

        $claim = FieldClaim::with('enrollment')->where('uid', $r['claim_id'])->where('instructor_id', $i->id)->first();
        if (! $claim || $claim->lesson_id !== (int) $r['lesson_id']) {
            return [404, ['result_id' => $r['result_id'], 'error' => 'claim_not_found']];
        }
        $isCorrection = $r['kind'] === 'correction';
        if ($isCorrection) {
            $original = FieldResult::where('uid', $r['corrects'] ?? '')->where('field_claim_id', $claim->id)->first();
            if (! $original) {
                return [422, ['result_id' => $r['result_id'], 'error' => 'invalid', 'errors' => ['corrects' => 'Not a result of this claim.']]];
            }
        } elseif ($claim->status === 'released' || ($claim->status === 'active' && $claim->expires_at->isPast())) {
            return [409, ['result_id' => $r['result_id'], 'error' => 'claim_expired']];
        } elseif ($claim->results()->where('kind', 'attempt')->exists()) {
            return [409, ['result_id' => $r['result_id'], 'error' => 'attempt_already_sent', 'hint' => 'Send a correction instead.']];
        }
        $lesson = $claim->lesson();
        if (! $lesson || (int) $r['version'] !== $claim->version) {
            return [422, ['result_id' => $r['result_id'], 'error' => 'invalid', 'errors' => ['version' => 'Not the version claimed.']]];
        }
        [$errors, $missing, $mismatches] = $this->check($lesson, $r);
        if ($errors) {
            return [422, ['result_id' => $r['result_id'], 'error' => 'invalid', 'errors' => $errors]];
        }

        $result = DB::transaction(function () use ($i, $r, $claim, $hash, $missing, $mismatches, $session) {
            $result = FieldResult::create([
                'uid' => $r['result_id'], 'field_claim_id' => $claim->id, 'practical_enrollment_id' => $claim->practical_enrollment_id,
                'lesson_id' => $claim->lesson_id, 'version' => $claim->version, 'attempt' => $claim->attempt,
                'instructor_id' => $i->id, 'instructor_name' => $i->name, 'instructor_licence' => $i->licence_no, 'instructor_ltc_licence' => $i->ltc_licence_no,
                'kind' => $r['kind'], 'corrects' => $r['corrects'] ?? null, 'reason' => $r['reason'] ?? null,
                'assessed_at' => $r['assessed_at'], 'values' => (object) ($r['values'] ?? []), 'grade' => $r['grade'],
                'safety_dismissal' => (bool) ($r['safety_dismissal'] ?? false), 'items_missing' => $missing, 'mismatches' => $mismatches, 'body_hash' => $hash,
                'activity' => Activity::clean($r['activity'] ?? null), 'field_session_id' => $session?->id, 'client_kind' => $session?->clientKey?->kind,
            ]);
            foreach ($r['files'] ?? [] as $f) {
                // A file already here (same SHA-256), such as a release signed once for two lessons, isn't asked for again.
                $held = FieldFile::where('sha256', $f['sha256'])->whereNotNull('path')->first();
                $result->files()->create(['file_ref' => $f['file_ref'], 'document_type' => $f['document_type'], 'filename' => $f['filename'],
                    'content_type' => $f['content_type'], 'size' => $f['size'], 'sha256' => $f['sha256'],
                    'path' => $held?->path, 'received_at' => $held ? now() : null]);
            }
            if ($claim->status === 'active') {
                $claim->update(['status' => 'completed']); // results arrived: no longer expires
            }
            $this->settle($result);

            return $result;
        });
        AuditEntry::record($result->kind === 'correction' ? 'result_correction_received' : 'result_received', "practical {$claim->enrollment->code}",
            ['result' => $result->uid, 'claim' => $claim->uid, 'lesson_id' => $result->lesson_id, 'grade' => $result->grade,
                'mismatches' => count($mismatches), 'items_missing' => count($missing), 'activity' => count($r['activity'] ?? []),
                'client' => $session?->clientKey?->kind], $i->email);

        return [201, $this->answer($result)];
    }

    /**
     * Each value against its item: unknown keys and wrong types are errors;
     * required items with no value are "missing"; required items whose value
     * doesn't meet the rule while the grade is pass (or all met while it
     * isn't) are mismatches, reported to staff but never changed.
     *
     * @return array{0: array, 1: list<string>, 2: list<array>}
     */
    private function check(array $lesson, array $r): array
    {
        $items = collect($lesson['items'])->keyBy('key');
        $values = $r['values'] ?? [];
        $errors = [];
        foreach ($values as $key => $v) {
            $item = $items->get($key);
            if (! $item || $item['kind'] === 'attachment') {
                $errors["values.{$key}"] = $item ? 'Attachments go in files, not values.' : 'Not an item of this lesson.';

                continue;
            }
            $ok = match ($item['kind']) {
                'pass_fail' => in_array($v, ['pass', 'fail'], true),
                // A rating is a whole 1..max; its `min` is the pass minimum (NexusLMS PracticalRules), checked below.
                'rating' => is_int($v) && $v >= 1 && $v <= ($item['max'] ?? 5),
                'score' => is_numeric($v) && $v >= 0 && (! isset($item['max']) || $v <= $item['max']),
                'number' => is_numeric($v),
                'hours' => is_numeric($v) && $v >= 0 && $v <= 24 * 14,
                'note' => is_string($v) && mb_strlen($v) <= 5000,
                default => false,
            };
            if (! $ok) {
                $errors["values.{$key}"] = "Not a valid {$item['kind']} value.";
            }
        }
        if ($r['kind'] === 'correction' && empty($r['reason'])) {
            $errors['reason'] = 'A correction needs a reason.';
        }
        if (($r['grade'] === 'dismissed') !== (bool) ($r['safety_dismissal'] ?? false)) {
            $errors['grade'] = 'A dismissal is grade "dismissed" with safety_dismissal true.';
        }
        $docs = array_column($r['files'] ?? [], 'document_type');
        $missing = [];
        $unmet = [];
        foreach ($items as $key => $item) {
            if (empty($item['required_to_pass'])) {
                continue;
            }
            if ($item['kind'] === 'attachment') {
                if (! in_array($item['document_type'] ?? $key, $docs, true) && ! in_array($key, array_column($r['files'] ?? [], 'file_ref'), true)) {
                    $missing[] = $key;
                }

                continue;
            }
            if (! array_key_exists($key, $values)) {
                $missing[] = $key;

                continue;
            }
            $v = $values[$key];
            $met = match ($item['kind']) {
                'pass_fail' => $v === 'pass',
                'score' => ! isset($item['pass_mark']) || $v >= $item['pass_mark'],
                'rating' => ! isset($item['min']) || $v >= $item['min'],
                'hours' => ! isset($item['min']) || $v >= $item['min'],
                default => true,
            };
            if (! $met) {
                $unmet[] = ['key' => $key, 'value' => $v];
            }
        }
        foreach ($lesson['required_documents'] ?? [] as $doc) {
            if (! in_array($doc, $docs, true)) {
                $missing[] = "document:{$doc}";
            }
        }
        $mismatches = [];
        if ($r['grade'] === 'pass') {
            foreach ($unmet as $u) {
                $mismatches[] = $u + ['note' => 'Graded pass, but this required item does not meet its rule.'];
            }
        } elseif ($r['grade'] === 'retest_needed' && $unmet === [] && $missing === []) {
            $mismatches[] = ['key' => null, 'note' => 'Graded retest needed, but every required item meets its rule.'];
        }

        return [$errors, $missing, $mismatches];
    }

    /** received while a file is still wanted; filed once every file is here. */
    public function settle(FieldResult $result): void
    {
        if (in_array($result->status, ['received', 'filed'], true)) {
            $result->update(['status' => $result->files()->whereNull('path')->exists() ? 'received' : 'filed']);
            if ($result->status === 'filed') {
                Upward::queueResult($result); // stage 6: handed up to the Sun on its next push
            }
        }
    }

    public function answer(FieldResult $result): array
    {
        $result->loadMissing('files');

        return [
            'result_id' => $result->uid, 'status' => $result->status,
            'items_missing' => $result->items_missing, 'mismatches' => $result->mismatches,
            'files_wanted' => $result->files->whereNull('path')->map(fn (FieldFile $f) => ['file_ref' => $f->file_ref, 'file_id' => $f->uid, 'upload' => "/v1/field/files/{$f->uid}"])->values()->all(),
        ];
    }

    /** API 4.7. */
    public function status(FieldResult $result): array
    {
        return [
            'result_id' => $result->uid, 'status' => $result->status, 'outcome' => $result->outcome,
            'files_missing' => $result->files()->whereNull('path')->pluck('file_ref')->all(),
            // To resume uploads after a dropped connection (2026-12-26): the same list POST /results answers with.
            'files_wanted' => $this->answer($result)['files_wanted'],
            'items_missing' => $result->items_missing, 'mismatches' => $result->mismatches,
            'recorded_at' => $result->recorded_at?->toIso8601ZuluString(), 'certificate_issued' => $result->certificate_issued,
        ] + ($result->status === 'refused' ? ['reason' => $result->refusal_reason] : []);
    }

    /** API 4.6: the bytes for a file the DMZ asked for. @return array{0: int, 1: array} */
    public function upload(Instructor $i, string $fileId, string $contentType, string $body): array
    {
        $file = FieldFile::with('result')->where('uid', $fileId)->first();
        if (! $file || $file->result->instructor_id !== $i->id) {
            return [404, ['error' => 'not_found']];
        }
        $sha = hash('sha256', $body);
        if ($file->path) {
            return $sha === $file->sha256 ? [200, ['file_id' => $file->uid, 'status' => 'received']] : [422, ['error' => 'file_mismatch']];
        }
        $type = strtolower(trim(explode(';', $contentType)[0]));
        if (strlen($body) !== (int) $file->size || $sha !== $file->sha256 || $type !== $file->content_type) {
            return [422, ['error' => 'file_mismatch']];
        }
        $path = "field-files/{$file->uid}";
        Storage::disk(self::DISK)->put($path, $body);
        $file->update(['path' => $path, 'received_at' => now()]);
        $this->settle($file->result);
        AuditEntry::record('field_file_received', "result {$file->result->uid}", ['file' => $file->uid, 'document_type' => $file->document_type, 'size' => $file->size], $i->email);

        return [200, ['file_id' => $file->uid, 'status' => 'received', 'result_status' => $file->result->fresh()->status]];
    }
}
