<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\Catalog;
use App\Models\EnrollmentRequest;
use App\Models\Event;
use App\Models\Group;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Models\Seat;
use App\Models\SunKey;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\SunInbox;
use App\Services\Relay\Handup;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Seats on the DMZs (round 6, intent/32 decisions 81-91, 104-110).
 *
 * NexusLMS keeps the truth: every seat arrives as seat.changed with its
 * permanent ID and is held here as last reported. A LEXaiNOVA console user
 * the DMZ administrator allowed (decisions 83-84) may issue seats to a
 * group, the seat IDs made here (87), or revoke an unused seat with the
 * reason (109). Either travels like an enrollment: handed up to the Sun,
 * collected by NexusLMS on its cycle, applied there, and reported back,
 * never calling NexusLMS or the Sun in reverse. Until then a new seat is
 * "pending" and counted nowhere, so it is never counted twice.
 */
class Seats
{
    public function __construct(private SunInbox $inbox) {}

    /**
     * Whether this DMZ hands up to a Sun (a Sun key lets one push to it).
     * Any other DMZ (the Sun, or one standing alone) applies console writes
     * itself.
     */
    public static function isSatellite(): bool
    {
        return SunKey::whereNull('revoked_at')->exists();
    }

    public static function isSun(): bool
    {
        return ! self::isSatellite();
    }

    /** seat.changed from NexusLMS (directly on the Sun, through the feed on a satellite). */
    public static function project(Event $event): void
    {
        $p = $event->payload;
        $at = Carbon::parse($event->occurred_at);
        $seat = Seat::firstOrNew(['uid' => $p['seat_id']]);
        if ($seat->changed_at && $seat->changed_at->gt($at)) {
            return; // an older state arriving late
        }
        $dmzId = isset($p['lms_user_id']) ? SchoolStudent::where('school_id', $event->school_id)->where('lms_user_id', $p['lms_user_id'])->first()?->person?->dmz_id : null;
        $pending = $seat->pending_action;
        if ($pending === 'issue' || ($pending === 'revoke' && $p['status'] === 'revoked')) {
            $pending = null; // NexusLMS applied it
        }
        $seat->fill([
            'school_id' => $event->school_id, 'lms_group_id' => $p['lms_group_id'], 'lms_course_id' => $p['lms_course_id'],
            'course_code' => $p['course_code'] ?? null, 'status' => $p['status'], 'pending_action' => $pending,
            'source' => $p['source'] ?? null, 'issued_from' => $p['issued_from'] ?? null, 'issued_by' => $p['issued_by'] ?? null,
            'order_id' => $p['order_id'] ?? null, 'lms_enrollment_id' => $p['lms_enrollment_id'] ?? null, 'dmz_id' => $dmzId ?? $seat->dmz_id,
            'used_at' => $p['used_at'] ?? null, 'revoked_at' => $p['revoked_at'] ?? null, 'revoked_by' => $p['revoked_by'] ?? null,
            'reason' => $p['reason'] ?? null, 'issued_at' => $p['issued_at'] ?? $seat->issued_at, 'changed_at' => $at, 'refusal' => null,
        ])->save();
    }

    /**
     * POST /v1/console/seats: seats for a group and course, with their IDs.
     *
     * @return array{0: int, 1: array}
     */
    public function issue(ConsoleAccess $access, array $body): array
    {
        $school = School::where('uid', $body['school_id'])->first();
        $catalog = $school ? Catalog::where('school_id', $school->id)->first() : null;
        if (! $school || ! $catalog) {
            return [422, ['error' => 'unknown_school', 'message' => 'This DMZ has no catalog for that school.']];
        }
        $group = Group::where('school_id', $school->id)->where('lms_group_id', $body['lms_group_id'])->first();
        if (! $group || $group->status === 'removed') {
            return [422, ['error' => 'unknown_group', 'message' => 'No such group at this school (groups arrive from NexusLMS).']];
        }
        if (! $access->allows($school->id, $group->company_id)) {
            return [403, ['error' => 'outside_scope', 'message' => 'That group is outside what this request may see.']];
        }
        $courseId = (int) $body['course_id'];
        $courses = array_map('intval', [...array_column($catalog->data['courses'] ?? [], 'id'), ...($catalog->data['unpublished_course_ids'] ?? [])]);
        if (! in_array($courseId, $courses, true)) {
            return [422, ['error' => 'unknown_course', 'message' => 'No such course at this school.']];
        }
        $key = 'seats:'.$body['request_id'];
        $hash = hash('sha256', json_encode([$school->uid, $group->lms_group_id, $courseId, (int) $body['quantity'], $body['note'] ?? null]));
        if ($existing = EnrollmentRequest::where('console_id', $access->console->id)->where('idempotency_key', $key)->first()) {
            return $existing->body_hash === $hash
                ? [202, $this->requestData($existing)]
                : [409, ['error' => 'idempotency_conflict', 'message' => 'This request_id was used before with different content.']];
        }
        $uids = array_map(fn () => 'seat_'.Str::lower((string) Str::ulid()), range(1, (int) $body['quantity']));
        $by = $access->rule->user;
        $request = DB::transaction(function () use ($access, $school, $group, $courseId, $body, $uids, $by, $key, $hash, $catalog) {
            $code = collect($catalog->data['courses'] ?? [])->firstWhere('id', $courseId)['code'] ?? null;
            $request = $this->request($access, $key, $hash, (string) $body['request_id'], [[
                'index' => 0, 'school_id' => $school->uid, 'type' => 'seats', 'lms_group_id' => (int) $group->lms_group_id, 'course_id' => $courseId,
                'quantity' => count($uids), 'seat_ids' => $uids, 'by' => $by, 'console' => $access->console->name,
                'note' => isset($body['note']) ? mb_substr((string) $body['note'], 0, 255) : null, 'company_id' => $group->company_id ?? Catalogs::INDEPENDENT,
            ]]);
            foreach ($uids as $uid) {
                Seat::create([
                    'uid' => $uid, 'school_id' => $school->id, 'lms_group_id' => $group->lms_group_id, 'lms_course_id' => $courseId,
                    'course_code' => $code, 'status' => Seat::PENDING, 'pending_action' => 'issue', 'source' => 'console',
                    'issued_from' => $access->console->name, 'issued_by' => $by, 'order_id' => (string) $body['request_id'],
                    'issued_at' => now(), 'receipt' => $request->receipt,
                ]);
            }
            AuditEntry::record('seats_issued', "group {$group->lms_group_id} at {$school->uid}", [
                'course_id' => $courseId, 'seat_ids' => $uids, 'note' => $body['note'] ?? null, 'receipt' => $request->receipt,
            ], "console {$access->console->name} for {$by}");

            return $request;
        });
        $this->sendOnIfSun($request);

        return [202, $this->requestData($request->fresh())];
    }

    /**
     * POST /v1/console/seats/{id}/revoke: an unused seat, with the reason
     * (decision 109). Applied by NexusLMS like an issue.
     *
     * @return array{0: int, 1: array}
     */
    public function revoke(ConsoleAccess $access, Seat $seat, string $reason): array
    {
        if ($seat->status !== 'available' || $seat->pending_action !== null) {
            return [409, ['error' => 'seat_not_revocable', 'status' => $seat->status, 'pending' => $seat->pending_action,
                'message' => 'Only an unused seat NexusLMS has applied can be revoked.']];
        }
        $key = 'revoke:'.$seat->uid.':'.substr(hash('sha256', $reason), 0, 16);
        $by = $access->rule->user;
        $request = DB::transaction(function () use ($access, $seat, $reason, $key, $by) {
            $request = $this->request($access, $key, hash('sha256', $key), 'REVOKE-'.$seat->uid, [[
                'index' => 0, 'school_id' => $seat->school->uid, 'type' => 'seat_revoke', 'seat_id' => $seat->uid,
                'reason' => mb_substr($reason, 0, 2000), 'by' => $by, 'console' => $access->console->name,
                'company_id' => Group::where('school_id', $seat->school_id)->where('lms_group_id', $seat->lms_group_id)->value('company_id') ?? Catalogs::INDEPENDENT,
            ]]);
            $seat->update(['pending_action' => 'revoke', 'receipt' => $request->receipt, 'refusal' => null]);
            AuditEntry::record('seat_revoke_sent', "seat {$seat->uid}", ['reason' => $reason, 'receipt' => $request->receipt], "console {$access->console->name} for {$by}");

            return $request;
        });
        $this->sendOnIfSun($request);

        return [202, $this->requestData($request->fresh())];
    }

    private function request(ConsoleAccess $access, string $key, string $hash, string $orderId, array $lines): EnrollmentRequest
    {
        return EnrollmentRequest::create([
            'receipt' => 'enr_'.Str::lower((string) Str::ulid()), 'console_id' => $access->console->id, 'kind' => 'seats',
            'requested_by' => $access->rule->user, 'idempotency_key' => $key, 'body_hash' => $hash, 'order_id' => $orderId,
            'source' => 'console', 'status' => 'received', 'lines' => $lines,
            'results' => array_map(fn ($l) => ['index' => $l['index'], 'status' => 'accepted'], $lines),
        ]);
    }

    /** Written on the Sun itself: straight into its inbox for NexusLMS (there is no Sun to hand up to). */
    private function sendOnIfSun(EnrollmentRequest $request): void
    {
        if (! self::isSun()) {
            return;
        }
        $this->inbox->collect(null, [Handup::request($request)]);
        $request->update(['collected_at' => now(), 'status' => 'collected']);
    }

    /**
     * What NexusLMS did with a console's seat request (a satellite hears it
     * from the Sun; the Sun from NexusLMS when the request was its own). A
     * refused issue never existed; a refused revoke leaves the seat as is.
     */
    public static function results(EnrollmentRequest $request, array $lines): void
    {
        if ($request->kind !== 'seats') {
            return;
        }
        foreach ($lines as $line) {
            if (($line['status'] ?? '') !== 'refused') {
                continue;
            }
            $message = mb_substr((string) ($line['message'] ?? $line['code'] ?? 'refused'), 0, 500);
            Seat::where('receipt', $request->receipt)->where('pending_action', 'issue')
                ->update(['status' => 'refused', 'pending_action' => null, 'refusal' => $message]);
            Seat::where('receipt', $request->receipt)->where('pending_action', 'revoke')
                ->update(['pending_action' => null, 'refusal' => $message]);
        }
    }

    public function requestData(EnrollmentRequest $r): array
    {
        $line = $r->lines[0] ?? [];

        return [
            'receipt' => $r->receipt, 'status' => $r->status, 'kind' => $line['type'] ?? null,
            'seat_ids' => $line['seat_ids'] ?? (isset($line['seat_id']) ? [$line['seat_id']] : []),
            'lines' => $r->results,
        ];
    }

    public static function data(Seat $s): array
    {
        return [
            'seat_id' => $s->uid, 'school' => $s->school?->uid, 'lms_group_id' => (int) $s->lms_group_id,
            'lms_course_id' => (int) $s->lms_course_id, 'course_code' => $s->course_code, 'status' => $s->status,
            'pending' => $s->pending_action, 'source' => $s->source, 'issued_from' => $s->issued_from, 'issued_by' => $s->issued_by,
            'order_id' => $s->order_id, 'lms_enrollment_id' => $s->lms_enrollment_id ? (int) $s->lms_enrollment_id : null,
            'dmz_student_id' => $s->dmz_id, 'issued_at' => $s->issued_at?->toIso8601ZuluString(), 'used_at' => $s->used_at?->toIso8601ZuluString(),
            'revoked_at' => $s->revoked_at?->toIso8601ZuluString(), 'revoked_by' => $s->revoked_by, 'reason' => $s->reason,
            'refusal' => $s->refusal, 'receipt' => $s->receipt,
        ];
    }

    /** A seat's history: every state NexusLMS reported, oldest first (decision 82). */
    public static function history(Seat $s): array
    {
        return Event::where('school_id', $s->school_id)->where('type', 'seat.changed')
            ->whereRaw("payload->>'seat_id' = ?", [$s->uid])->orderBy('occurred_at')->orderBy('id')->get()
            ->map(fn (Event $e) => ['at' => Carbon::parse($e->occurred_at)->toIso8601ZuluString()] + array_intersect_key($e->payload,
                array_flip(['status', 'lms_enrollment_id', 'issued_from', 'issued_by', 'revoked_by', 'reason'])))->all();
    }
}
