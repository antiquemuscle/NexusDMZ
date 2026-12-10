<?php

namespace App\Services\Enroll;

use App\Models\Report;
use App\Models\ReportEvent;
use App\Models\SchoolStudent;
use App\Support\Seq;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The reporting channel (round 3 stage 7, decisions 68-75). The Sun raises
 * reports; they are pushed to the satellites holding the student and read
 * by consoles, whose notes and resolutions come back up on the next push.
 * A report stays open until resolved with a reason; every step is kept.
 * Reports never carry a sensitive value.
 */
class Reports
{
    /** On the Sun: a new open report, with its "raised" step. */
    public function raise(string $kind, ?int $schoolId, string $summary, array $details = [], ?int $lmsUserId = null, ?string $dmzId = null, ?string $companyId = null): Report
    {
        if ($dmzId === null && $lmsUserId !== null && $schoolId !== null) {
            $dmzId = SchoolStudent::join('people', 'people.id', '=', 'school_students.person_id')
                ->where('school_students.school_id', $schoolId)->where('school_students.lms_user_id', $lmsUserId)->value('people.dmz_id');
        }

        return DB::transaction(function () use ($kind, $schoolId, $summary, $details, $lmsUserId, $dmzId, $companyId) {
            $report = Report::create([
                'uid' => 'rpt_'.Str::lower((string) Str::ulid()),
                'kind' => $kind, 'school_id' => $schoolId, 'dmz_id' => $dmzId, 'lms_user_id' => $lmsUserId,
                'company_id' => $companyId === Catalogs::INDEPENDENT ? null : $companyId,
                'summary' => mb_substr($summary, 0, 500), 'details' => $details, 'seq' => Seq::next(),
            ]);
            $this->event($report, 'raised', 'Sun DMZ', null);

            return $report;
        });
    }

    /** A step on a report (here, or from a satellite with its own uid); idempotent by uid. */
    public function event(Report $report, string $action, ?string $by, ?string $note, ?string $uid = null, $at = null, bool $sent = true): ReportEvent
    {
        if ($uid && ($existing = ReportEvent::where('uid', $uid)->first())) {
            return $existing;
        }
        $event = ReportEvent::create([
            'uid' => $uid ?? 'rev_'.Str::lower((string) Str::ulid()),
            'report_id' => $report->id, 'action' => $action, 'by' => $by, 'note' => $note,
            'at' => $at ?? now(), 'sent_at' => $sent ? now() : null,
        ]);
        if ($action === 'resolved' && $report->status !== 'resolved') {
            $report->update(['status' => 'resolved', 'resolution' => $note, 'resolved_by' => $by, 'resolved_at' => $event->at]);
        }

        return $event;
    }

    /** On the Sun: console steps handed up by a satellite. */
    public function applyFromSatellite(array $events): void
    {
        foreach ($events as $e) {
            $report = Report::where('uid', $e['report'] ?? '')->first();
            if (! $report || ! in_array($e['action'] ?? '', ['viewed', 'noted', 'resolved'], true)) {
                continue;
            }
            DB::transaction(function () use ($report, $e) {
                $this->event($report, $e['action'], $e['by'] ?? null, $e['note'] ?? null, $e['uid'], Carbon::parse($e['at']));
                $report->update(['seq' => Seq::next()]);
            });
        }
    }

    /** A report as it travels to a satellite and to consoles. */
    public static function data(Report $r, bool $withEvents = true): array
    {
        return [
            'uid' => $r->uid,
            'kind' => $r->kind,
            'school' => $r->school ? ['uid' => $r->school->uid, 'name' => $r->school->name] : null,
            'dmz_student_id' => $r->dmz_id,
            'lms_user_id' => $r->lms_user_id,
            'company_id' => $r->company_id,
            'summary' => $r->summary,
            'details' => $r->details,
            'status' => $r->status,
            'resolution' => $r->resolution,
            'resolved_by' => $r->resolved_by,
            'resolved_at' => $r->resolved_at?->toIso8601ZuluString(),
            'raised_at' => $r->created_at->toIso8601ZuluString(),
        ] + ($withEvents ? ['events' => $r->events->map(fn (ReportEvent $e) => [
            'uid' => $e->uid, 'action' => $e->action, 'by' => $e->by, 'note' => $e->note, 'at' => $e->at->toIso8601ZuluString(),
        ])->all()] : []);
    }
}
