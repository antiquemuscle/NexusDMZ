<?php

namespace App\Services\Enroll;

use App\Models\Catalog;
use App\Models\Company;
use App\Models\InboundRequest;
use App\Models\InboxItem;
use App\Models\Satellite;
use App\Models\School;
use App\Models\Setting;
use App\Services\StudentRequests;
use App\Support\Seq;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * On the Sun (round 3 stages 3-5): enrollments collected from satellites,
 * split per school for NexusLMS to fetch on its cycle, and the results
 * NexusLMS reports back. Each change bumps the request's position so the
 * satellite it came from gets the update on the next push (an update is
 * also the satellite's sign that the Sun has the request).
 */
class SunInbox
{
    public function __construct(private Reports $reports) {}

    /** Requests a satellite handed up in its answer to a push. */
    public function collect(?Satellite $satellite, array $requests): void
    {
        foreach ($requests as $r) {
            DB::transaction(function () use ($satellite, $r) {
                // No satellite: a console request written on the Sun itself (round 6).
                $inbound = InboundRequest::where('satellite_id', $satellite?->id)->where('receipt', $r['receipt'])->lockForUpdate()->first();
                if ($inbound) {
                    $inbound->update(['seq' => Seq::next()]); // tell it again: the earlier update may not have arrived

                    return;
                }
                $results = collect($r['results'] ?? [])->keyBy('index');
                $refused = [];
                $bySchool = [];
                foreach ($r['lines'] ?? [] as $line) {
                    $res = $results->get($line['index']);
                    // A line held for review (user, 2026-12-19) stays at its DMZ, like a refused one; the report points to it.
                    if (in_array($res['status'] ?? 'accepted', ['refused', 'held'], true)) {
                        $refused[] = array_intersect_key($line, array_flip(['index', 'school_id', 'type', 'course_id', 'email'])) + array_intersect_key($res, array_flip(['code', 'message', 'key', 'review']));

                        continue;
                    }
                    $bySchool[$line['school_id']][] = $line;
                }
                $inbound = InboundRequest::create([
                    'satellite_id' => $satellite?->id, 'receipt' => $r['receipt'], 'order_id' => $r['order_id'],
                    'source' => $r['source'] ?? null, 'platform' => $r['platform'] ?? null,
                    'refused' => $refused, 'seq' => Seq::next(),
                    'invitation_uid' => $r['invitation_id'] ?? null,
                ]);
                $sensitive = (array) ($r['sensitive'] ?? []);
                $companies = Company::pluck('name', 'company_id');
                foreach ($bySchool as $uid => $lines) {
                    $school = School::where('uid', $uid)->first();
                    if (! $school) {
                        foreach ($lines as $line) {
                            $refused[] = ['index' => $line['index'], 'school_id' => $uid, 'code' => 'unknown_school', 'message' => 'The Sun does not know this school.'];
                        }
                        $inbound->update(['refused' => $refused]);

                        continue;
                    }
                    $secret = array_intersect_key($sensitive, array_flip(array_map('strval', array_column($lines, 'index'))));
                    // The company's name: the Sun's, else the school's group carrying the ID.
                    $names = collect(Catalog::where('school_id', $school->id)->value('data')['groups'] ?? [])
                        ->filter(fn ($g) => filled($g['company_id'] ?? null))->pluck('name', 'company_id')->merge($companies);
                    InboxItem::create([
                        'ref' => 'inb_'.Str::lower((string) Str::ulid()),
                        'inbound_request_id' => $inbound->id,
                        'school_id' => $school->id,
                        'payload' => [
                            'order_id' => $r['order_id'], 'purchaser' => $r['purchaser'] ?? null, 'source' => $r['source'] ?? null,
                            'platform' => $r['platform'] ?? null, 'satellite' => $satellite?->name ?? Invitations::here(),
                            'invitation_id' => $r['invitation_id'] ?? null,
                            'lines' => array_map(fn ($l) => $l + ['company' => $names[$l['company_id'] ?? ''] ?? null], $lines),
                        ],
                        'sensitive' => $secret === [] ? null : Crypt::encryptString(json_encode($secret)),
                    ]);
                }
                Invitations::inboundUpdated($inbound, self::update($inbound)['status']);
                OrderReviews::alert((string) $r['order_id'], $satellite?->name ?? ($r['platform'] ?? null), array_map(fn ($l) => [
                    'school_id' => School::where('uid', $l['school_id'] ?? '')->value('id'), 'course_id' => $l['course_id'] ?? null,
                    'email' => $l['email'] ?? null, 'message' => $l['message'] ?? null,
                ], $refused));
                foreach ($refused as $line) {
                    $this->reports->raise('refused_enrollment', School::where('uid', $line['school_id'] ?? '')->value('id'),
                        isset($line['review']) ? "Enrollment line held for review ({$line['review']}): {$line['message']}" : "Enrollment line refused ({$line['code']}): {$line['message']}",
                        ['receipt' => $r['receipt'], 'order_id' => $r['order_id'], 'platform' => $r['platform'] ?? null, 'satellite' => $satellite?->name] + $line);
                }
            });
        }
    }

    /** GET /v1/inbox: what is waiting for this school (re-offered until its results arrive). */
    public function waiting(School $school, ?int $cycleSeconds): array
    {
        $school->forceFill(['last_cycle_at' => now()] + ($cycleSeconds ? ['cycle_seconds' => $cycleSeconds] : []))->saveQuietly();
        $items = InboxItem::where('school_id', $school->id)->whereIn('status', ['waiting', 'at_school'])->orderBy('id')->limit(50)->get();
        foreach ($items->where('status', 'waiting') as $item) {
            DB::transaction(function () use ($item) {
                $item->update(['status' => 'at_school', 'fetched_at' => now()]);
                $item->request->update(['seq' => Seq::next()]);
            });
        }

        return $items->map(function (InboxItem $item) {
            $secret = $item->sensitiveValues();
            $p = $item->payload;
            $p['lines'] = array_map(function ($l) use ($secret) {
                $l['profile'] = (array) ($l['profile'] ?? []) + (array) ($secret[(string) $l['index']] ?? []);
                unset($l['sensitive_keys']);

                return $l;
            }, $p['lines']);

            return ['ref' => $item->ref] + $p;
        })->values()->all();
    }

    /**
     * POST /v1/inbox/results: what NexusLMS did with each line. Sensitive
     * values go now. Refusals and skipped values become reports; a skipped
     * value that differs in a never-change field (decision 72) is a
     * mismatch. Never a value, only keys.
     */
    public function results(School $school, array $results): array
    {
        $neverChange = (array) Setting::get(Setting::NEVER_CHANGE, []);
        $done = 0;
        foreach ($results as $res) {
            $item = InboxItem::where('school_id', $school->id)->where('ref', $res['ref'] ?? '')->first();
            if (! $item || $item->status === 'done') {
                continue;
            }
            DB::transaction(function () use ($item, $res, $school, $neverChange) {
                $lines = array_values($res['lines'] ?? []);
                // Certificate fields (2026-12-26): the values never sit in the results; kept
                // encrypted until they reach the console's DMZ, at most five minutes.
                $types = collect($item->payload['lines'] ?? [])->pluck('type', 'index');
                $released = [];
                foreach ($lines as $i => $l) {
                    if (array_key_exists('fields', $l)) {
                        if (($types[$l['index'] ?? -1] ?? null) === 'certificate_fields' && ($l['status'] ?? '') === 'ready' && is_array($l['fields'])) {
                            $released[(string) $l['index']] = $l['fields'];
                        }
                        unset($lines[$i]['fields']);
                    }
                }
                $item->update(['status' => 'done', 'result' => $lines, 'done_at' => now(), 'sensitive' => null]
                    + ($released === [] ? [] : ['released' => Crypt::encryptString(json_encode($released)), 'released_at' => now()]));
                $item->request->update(['seq' => Seq::next()]);
                Invitations::inboundUpdated($item->request, self::update($item->request)['status']);
                if ($item->request->satellite_id === null) {
                    RequestUpdate::apply(self::update($item->request)); // written on the Sun itself (round 6)
                    $item->update(['released' => null]); // kept with the request now
                }
                $byIndex = collect($item->payload['lines'])->keyBy('index');
                // Lines the school refused go to review at their DMZ (user, 2026-12-19).
                OrderReviews::alert((string) $item->payload['order_id'], $item->payload['satellite'] ?? null, collect($lines)
                    ->filter(fn ($l) => ($l['status'] ?? '') === 'refused' && ! in_array($byIndex->get($l['index'] ?? -1)['type'] ?? '', StudentRequests::LINE_TYPES, true))
                    ->map(fn ($l) => ['school_id' => $school->id, 'course_id' => $byIndex->get($l['index'])['course_id'] ?? null,
                        'email' => $byIndex->get($l['index'])['email'] ?? null, 'message' => 'The school refused it: '.($l['message'] ?? 'no reason given')])->values()->all());
                foreach ($lines as $line) {
                    $orig = $byIndex->get($line['index'] ?? -1) ?? [];
                    $ctx = ['receipt' => $item->request->receipt, 'order_id' => $item->payload['order_id'], 'satellite' => $item->payload['satellite'] ?? null, 'index' => $line['index'] ?? null, 'course_id' => $orig['course_id'] ?? null, 'email' => $orig['email'] ?? null];
                    $user = isset($line['lms_user_id']) ? (int) $line['lms_user_id'] : null;
                    $company = $orig['company_id'] ?? null;
                    // Round 11: a refused revoke or status line is answered to its console, not a refused enrollment.
                    if (($line['status'] ?? '') === 'refused' && ! in_array($orig['type'] ?? '', StudentRequests::LINE_TYPES, true)) {
                        $this->reports->raise('refused_enrollment', $school->id, 'The school refused the enrollment: '.($line['message'] ?? 'no reason given'), $ctx + ['code' => 'school_refused', 'message' => $line['message'] ?? null], $user, null, $company);
                    }
                    foreach ($line['skipped_values'] ?? [] as $skip) {
                        $key = (string) ($skip['key'] ?? '');
                        $mismatch = ! empty($skip['differs']) && in_array($key, $neverChange, true);
                        if (empty($skip['differs']) && ! $mismatch && str_starts_with((string) ($skip['reason'] ?? ''), 'Already filled')) {
                            continue; // the same value was sent again: nothing to review
                        }
                        $this->reports->raise($mismatch ? 'never_change_mismatch' : 'skipped_value', $school->id,
                            $mismatch ? "A field that never changes ({$key}) arrived with a different value." : "A value for {$key} was not saved: ".($skip['reason'] ?? ''),
                            $ctx + ['key' => $key, 'reason' => $skip['reason'] ?? null], $user, null, $company);
                    }
                }
            });
            $done++;
        }

        return ['done' => $done];
    }

    /** The update a satellite gets for one of its requests: status and every line's result. */
    public static function update(InboundRequest $inbound): array
    {
        $items = $inbound->items()->get();
        $released = [];
        foreach ($items as $item) {
            $released += $item->releasedValues(); // certificate fields on their way to the console's DMZ
        }
        $lines = collect($inbound->refused)->map(fn ($l) => ['index' => $l['index'], 'status' => 'refused'] + array_intersect_key($l, array_flip(['code', 'message', 'key'])));
        foreach ($items as $item) {
            $results = collect($item->result ?? [])->keyBy('index');
            foreach ($item->payload['lines'] as $l) {
                $lines->push($results->get($l['index']) ?? ['index' => $l['index'], 'status' => 'accepted']);
            }
        }
        $lines = $lines->sortBy('index')->values();
        $refusedAll = $lines->every(fn ($l) => $l['status'] === 'refused');
        $status = match (true) {
            $items->isEmpty() || ($items->every(fn ($i) => $i->status === 'done') && $refusedAll) => 'refused',
            $items->contains(fn ($i) => $i->status === 'waiting') => 'collected',
            $items->contains(fn ($i) => $i->status === 'at_school') => 'at_school',
            $lines->contains(fn ($l) => $l['status'] === 'refused') => 'partial',
            default => 'completed',
        };

        return ['kind' => 'enrollment_update', 'receipt' => $inbound->receipt, 'status' => $status, 'lines' => $lines->all()]
            + ($released === [] ? [] : ['released' => $released]);
    }
}
