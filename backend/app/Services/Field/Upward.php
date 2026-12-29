<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\FieldFile;
use App\Models\FieldOutbox;
use App\Models\FieldResult;
use Illuminate\Support\Carbon;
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
            'instructor' => ['name' => $r->instructor_name, 'licence' => $r->instructor_licence] + ($r->instructor_ltc_licence !== null ? ['ltc_licence' => $r->instructor_ltc_licence] : []),
            'files' => $r->files->map(fn (FieldFile $f) => ['file_id' => $f->uid, 'file_ref' => $f->file_ref, 'document_type' => $f->document_type,
                'filename' => $f->filename, 'content_type' => $f->content_type, 'size' => (int) $f->size, 'sha256' => $f->sha256])->values()->all(),
            'timeline' => self::timeline($r),
        ]]);
    }

    /**
     * Everything this DMZ and the kiosk know about how the result came to be,
     * by time (user, 2026-12-13): the class offered and claimed, the lesson
     * claimed, the instructor's sign-in and app, the kiosk's own activity,
     * the result and each file received. NexusLMS writes each entry to the
     * enrollment's audit trail; consoles see it with the record.
     *
     * @return list<array{at: string, event: string, source: string, detail?: array}>
     */
    public static function timeline(FieldResult $r): array
    {
        $r->loadMissing(['files', 'claim']);
        $t = [];
        $add = function ($at, string $event, string $source, array $detail = []) use (&$t) {
            if ($at) {
                $t[] = ['at' => Carbon::parse($at)->utc()->toIso8601ZuluString(), 'event' => $event, 'source' => $source]
                    + (($detail = array_filter($detail, fn ($v) => $v !== null)) ? ['detail' => $detail] : []);
            }
        };
        $offer = DB::table('field_offer_students')->join('field_offers', 'field_offers.id', '=', 'field_offer_students.field_offer_id')
            ->leftJoin('field_locations', 'field_locations.id', '=', 'field_offers.field_location_id')
            ->where('field_offer_students.practical_enrollment_id', $r->practical_enrollment_id)
            ->where('field_offers.field_class_id', $r->claim?->field_class_id)
            ->select('field_offers.uid', 'field_offers.created_at', 'field_offers.claimed_at', 'field_offers.session_date', 'field_locations.name as location', 'field_offer_students.fit')
            ->first();
        if ($offer) {
            $add($offer->created_at, 'class_offered', 'kioskdmz', ['offer' => $offer->uid, 'session_date' => $offer->session_date, 'location' => $offer->location, 'fit' => $offer->fit]);
            $add($offer->claimed_at, 'class_claimed', 'kioskdmz', ['offer' => $offer->uid, 'instructor' => $r->instructor_name]);
        }
        $add($r->claim?->created_at, 'lesson_claimed', 'kioskdmz', ['claim' => $r->claim?->uid, 'lesson_id' => $r->lesson_id, 'attempt' => $r->attempt]);
        if ($r->field_session_id && ($s = DB::table('field_sessions')->find($r->field_session_id))) {
            $add($s->created_at, 'instructor_signed_in', 'kioskdmz', ['instructor' => $r->instructor_name, 'app' => $r->client_kind, 'session' => $s->prefix]);
        }
        foreach ($r->activity ?? [] as $a) {
            $add($a['at'], $a['event'], 'kiosk', ($a['detail'] ?? []) + (isset($a['app']) ? ['app' => $a['app']] : []));
        }
        $add($r->assessed_at, 'assessed', 'kiosk', ['grade' => $r->grade, 'instructor' => $r->instructor_name]);
        $add($r->created_at, $r->kind === 'correction' ? 'correction_received' : 'result_received', 'kioskdmz',
            ['result' => $r->uid, 'app' => $r->client_kind, 'items_missing' => count($r->items_missing ?? []), 'mismatches' => count($r->mismatches ?? [])]);
        foreach ($r->files as $f) {
            $add($f->received_at, 'file_received', 'kioskdmz', ['document_type' => $f->document_type, 'filename' => $f->filename, 'size' => (int) $f->size]);
        }
        $add(now(), 'filed', 'kioskdmz');
        usort($t, fn ($x, $y) => strcmp($x['at'], $y['at']));

        return $t;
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
            if ($r->kind === 'attempt' && in_array($a['status'], ['recorded', 'refused'], true)) {
                app(Dispatch::class)->studentDone($r->claim, 'finished'); // the student's last lesson of the class
            }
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
