<?php

namespace App\Http\Controllers\Field;

use App\Models\AuditEntry;
use App\Models\FieldClaim;
use App\Models\FieldClass;
use App\Models\FieldFile;
use App\Models\FieldResult;
use App\Models\FieldSession;
use App\Services\Field\Activity;
use App\Services\Field\Claims;
use App\Services\Field\Dispatch;
use App\Services\Field\Lookup;
use App\Services\Field\Results;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** The field API after sign-in (instructor API 4.2-4.7, stage 3). */
class DeskController
{
    public function __construct(private Lookup $lookup, private Claims $claims, private Results $results) {}

    private function session(Request $r): FieldSession
    {
        return $r->attributes->get('field_session');
    }

    private function err(string $error, int $status, array $extra = [])
    {
        return response()->json(['format_version' => '1', 'error' => $error] + $extra, $status);
    }

    /** 4.2 */
    public function lookup(Request $request)
    {
        $data = $request->validate(['code' => ['required', 'string', 'max:30'], 'last_name' => ['nullable', 'string', 'max:255'], 'scanned' => ['boolean']]);
        $i = $this->session($request)->instructor;
        if ($this->lookup->isLocked($i)) {
            return $this->err('locked', 423);
        }
        if (empty($data['scanned']) && empty($data['last_name'])) {
            return $this->err('invalid', 422, ['errors' => ['last_name' => 'A typed code needs the last name.']]);
        }
        $p = $this->lookup->find($i, $data['code'], $data['last_name'] ?? null, (bool) ($data['scanned'] ?? false));
        if (! $p) {
            return $this->lookup->isLocked($i->fresh()) ? $this->err('locked', 423) : $this->err('not_found', 404);
        }

        return response()->json(['format_version' => '1'] + $this->lookup->view($p, $i));
    }

    /** 4.3: claim lessons of one enrollment (found again by code, as a lookup). */
    public function claim(Request $request)
    {
        $data = $request->validate([
            'code' => ['required', 'string', 'max:30'], 'last_name' => ['nullable', 'string', 'max:255'], 'scanned' => ['boolean'],
            'lesson_ids' => ['required'], 'lesson_ids.*' => ['integer'], 'session_id' => ['nullable', 'string', 'max:40'],
        ]);
        $session = $this->session($request);
        $i = $session->instructor;
        if ($data['lesson_ids'] !== 'all_available' && ! is_array($data['lesson_ids'])) {
            return $this->err('invalid', 422, ['errors' => ['lesson_ids' => 'A list of lesson IDs, or "all_available".']]);
        }
        $class = null;
        if (! empty($data['session_id'])) {
            $class = FieldClass::where('uid', $data['session_id'])->where('instructor_id', $i->id)->whereNull('released_at')->first();
            if (! $class) {
                return $this->err('session_not_found', 404);
            }
        }
        if ($this->lookup->isLocked($i)) {
            return $this->err('locked', 423);
        }
        if (empty($data['scanned']) && empty($data['last_name'])) {
            return $this->err('invalid', 422, ['errors' => ['last_name' => 'A typed code needs the last name.']]);
        }
        $p = $this->lookup->find($i, $data['code'], $data['last_name'] ?? null, (bool) ($data['scanned'] ?? false));
        if (! $p) {
            return $this->lookup->isLocked($i->fresh()) ? $this->err('locked', 423) : $this->err('not_found', 404);
        }
        $out = $this->claims->claim($i, $p, $data['lesson_ids'], $class);

        return response()->json(['format_version' => '1', 'refused' => $out['refused'],
            'package' => $out['claimed'] ? $this->claims->package($p, $out['claimed'], $i, $session->clientKey) : null], $out['claimed'] ? 201 : 409);
    }

    /** My claims that are live or have results waiting. */
    public function claims(Request $request)
    {
        $i = $this->session($request)->instructor;
        $rows = FieldClaim::with('enrollment')->where('instructor_id', $i->id)
            ->where(fn ($q) => $q->where(fn ($q) => $q->live())->orWhere('status', 'completed'))->latest('id')->limit(500)->get();

        return response()->json(['format_version' => '1', 'claims' => $rows->map(fn (FieldClaim $c) => [
            'claim_id' => $c->uid, 'code' => $c->enrollment->code, 'student' => $c->enrollment->studentName(),
            'course' => $c->enrollment->course['title'] ?? '', 'lesson_id' => $c->lesson_id, 'title' => $c->lesson()['title'] ?? '',
            'attempt' => $c->attempt, 'status' => $c->status === 'completed' ? 'results_sent' : 'active',
            'expires_at' => $c->expires_at->toIso8601ZuluString(), 'session_id' => $c->fieldClass?->uid,
            'readiness' => $c->enrollment->readiness(),
        ])->all()]);
    }

    public function package(Request $request, string $claimId)
    {
        $session = $this->session($request);
        $c = FieldClaim::with('enrollment')->where('uid', $claimId)->where('instructor_id', $session->instructor_id)->first();
        if (! $c || ! $c->isLive()) {
            return $this->err('claim_not_found', 404);
        }

        return response()->json(['format_version' => '1', 'package' => $this->claims->package($c->enrollment, [$c], $session->instructor, $session->clientKey)]);
    }

    public function release(Request $request, string $claimId)
    {
        $i = $this->session($request)->instructor;
        $c = FieldClaim::with('enrollment')->where('uid', $claimId)->where('instructor_id', $i->id)->first();
        if (! $c) {
            return $this->err('claim_not_found', 404);
        }

        // Why one student's lesson is given up (2026-12-26): told to NexusLMS with class_done, neutral words only.
        $reason = $request->validate(['reason' => ['nullable', 'in:no_show,rescheduled,released']])['reason'] ?? 'released';
        if (! $this->claims->release($c, $i->email, $reason)) {
            return $this->err('claim_has_results', 409);
        }
        app(Dispatch::class)->studentDone($c->fresh(), $reason);

        return response()->noContent();
    }

    /** 4.3a: a whole class. */
    public function openSession(Request $request)
    {
        $data = $request->validate([
            'label' => ['nullable', 'string', 'max:120'], 'session_date' => ['required', 'date_format:Y-m-d', 'after_or_equal:'.now()->subDay()->toDateString()],
            'students' => ['required', 'array', 'min:1', 'max:'.FieldClass::MAX_STUDENTS],
            'students.*.code' => ['required', 'string', 'max:30'], 'students.*.last_name' => ['nullable', 'string', 'max:255'],
            'students.*.scanned' => ['boolean'], 'students.*.lessons' => ['required'], 'students.*.lessons.*' => ['integer'],
        ]);
        $session = $this->session($request);
        $i = $session->instructor;
        if ($this->lookup->isLocked($i)) {
            return $this->err('locked', 423);
        }
        $class = $this->claims->openClass($i, $data['label'] ?? null, $data['session_date']);
        $students = [];
        foreach ($data['students'] as $pos => $s) {
            if ($this->lookup->isLocked($i->fresh())) {
                $students[] = ['position' => $pos, 'status' => 'not_looked_up', 'reason' => 'locked'];

                continue;
            }
            $lessons = $s['lessons'] === 'all_available' ? 'all_available' : (is_array($s['lessons']) ? $s['lessons'] : []);
            $p = (empty($s['scanned']) && empty($s['last_name'])) ? null : $this->lookup->find($i, $s['code'], $s['last_name'] ?? null, (bool) ($s['scanned'] ?? false));
            if (! $p) {
                $students[] = ['position' => $pos, 'status' => 'not_found'];

                continue;
            }
            $out = $this->claims->claim($i, $p, $lessons, $class);
            $students[] = ['position' => $pos, 'status' => ! $out['claimed'] ? 'refused' : ($out['refused'] ? 'partly_claimed' : 'claimed')]
                + ($out['refused'] ? ['refused' => $out['refused']] : [])
                + ($out['claimed'] ? ['package' => $this->claims->package($p, $out['claimed'], $i, $session->clientKey)] : []);
        }
        AuditEntry::record('field_session_opened', "session {$class->uid}", ['date' => $data['session_date'], 'students' => count($students)], $i->email);

        return response()->json(['format_version' => '1'] + $this->classHead($class, $session) + ['students' => $students], 201);
    }

    public function sessionPackage(Request $request, string $sessionId)
    {
        $session = $this->session($request);
        $class = FieldClass::where('uid', $sessionId)->where('instructor_id', $session->instructor_id)->whereNull('released_at')->first();
        if (! $class) {
            return $this->err('session_not_found', 404);
        }
        $students = $class->claims()->live()->with('enrollment')->get()->groupBy('practical_enrollment_id')
            ->map(fn ($claims) => ['status' => 'claimed', 'package' => $this->claims->package($claims->first()->enrollment, $claims->all(), $session->instructor, $session->clientKey)])
            ->values()->all();

        return response()->json(['format_version' => '1'] + $this->classHead($class, $session) + ['students' => $students]);
    }

    public function closeSession(Request $request, string $sessionId)
    {
        $i = $this->session($request)->instructor;
        $class = FieldClass::where('uid', $sessionId)->where('instructor_id', $i->id)->whereNull('released_at')->first();
        if (! $class) {
            return $this->err('session_not_found', 404);
        }
        $this->claims->releaseClass($class, $i->email);

        return response()->noContent();
    }

    private function classHead(FieldClass $class, FieldSession $session): array
    {
        return ['session_id' => $class->uid, 'label' => $class->label, 'session_date' => $class->session_date->toDateString(),
            'expires_at' => $class->expires_at->toIso8601ZuluString(), 'store_offline' => $session->clientKey->offlinePackages() && ! $session->instructor->isExternal()];
    }

    /** 4.8: proposed classes at my locations (dispatch). */
    public function offers(Request $request, Dispatch $dispatch)
    {
        return response()->json(['format_version' => '1', 'offers' => $dispatch->offersFor($this->session($request)->instructor)->map(fn ($o) => $dispatch->preview($o))->values()->all()]);
    }

    /** 4.8: the first to claim a proposed class gets it. */
    public function claimOffer(Request $request, Dispatch $dispatch, string $offerId)
    {
        $session = $this->session($request);
        [$status, $body] = $dispatch->claim($session->instructor, $offerId, $session->clientKey);

        return response()->json(['format_version' => '1'] + $body, $status);
    }

    /** 4.5 */
    public function sendResults(Request $request)
    {
        $data = $request->validate([
            'results' => ['required', 'array', 'min:1', 'max:'.Results::BATCH],
            'results.*.result_id' => ['required', 'uuid'],
            'results.*.claim_id' => ['required', 'string', 'max:40'],
            'results.*.lesson_id' => ['required', 'integer'],
            'results.*.version' => ['required', 'integer', 'min:1'],
            'results.*.kind' => ['required', Rule::in(['attempt', 'correction'])],
            'results.*.corrects' => ['nullable', 'required_if:results.*.kind,correction', 'uuid'],
            'results.*.reason' => ['nullable', 'string', 'max:2000'],
            'results.*.assessed_at' => ['required', 'date', 'before_or_equal:'.now()->addHour()->toIso8601String()],
            'results.*.values' => ['present', 'array'],
            'results.*.grade' => ['required', Rule::in(['pass', 'retest_needed', 'dismissed'])],
            'results.*.safety_dismissal' => ['boolean'],
            'results.*.files' => ['array', 'max:20'],
            'results.*.files.*.file_ref' => ['required', 'string', 'max:120'],
            'results.*.files.*.document_type' => ['required', 'string', 'max:64'],
            'results.*.files.*.filename' => ['required', 'string', 'max:255'],
            'results.*.files.*.content_type' => ['required', Rule::in(FieldFile::TYPES)],
            'results.*.files.*.size' => ['required', 'integer', 'min:1', 'max:'.FieldFile::MAX_BYTES],
            'results.*.files.*.sha256' => ['required', 'regex:/^[0-9a-f]{64}$/'],
            'results.*.activity' => ['nullable', 'array'],
        ]);
        // The kiosk's activity list (user, 2026-12-13): times and plain facts only.
        $errors = [];
        foreach ($request->input('results') as $n => $r) {
            $errors += Activity::check($r['activity'] ?? null, "results.{$n}.activity");
        }
        if ($errors) {
            return $this->err('invalid', 422, ['errors' => $errors]);
        }
        $session = $this->session($request);
        $i = $session->instructor;
        $answers = [];
        $worst = 200;
        foreach ($request->input('results') as $r) {
            [$status, $answer] = $this->results->receive($i, $r, $session);
            $answers[] = $answer;
            $worst = max($worst, $status === 201 ? 200 : $status);
        }

        // One result: its own status; a batch: 200 with each answer (207-style), so one refusal never hides the rest.
        return response()->json(['format_version' => '1', 'results' => $answers], count($answers) === 1 ? ($worst === 200 ? 201 : $worst) : 200);
    }

    /** 4.6 */
    public function upload(Request $request, string $fileId)
    {
        [$status, $body] = $this->results->upload($this->session($request)->instructor, $fileId, (string) $request->header('Content-Type', ''), $request->getContent());

        return response()->json(['format_version' => '1'] + $body, $status);
    }

    /** 4.7 */
    public function result(Request $request, string $resultId)
    {
        $r = FieldResult::where('uid', $resultId)->where('instructor_id', $this->session($request)->instructor_id)->first();

        return $r ? response()->json(['format_version' => '1'] + $this->results->status($r)) : $this->err('not_found', 404);
    }
}
