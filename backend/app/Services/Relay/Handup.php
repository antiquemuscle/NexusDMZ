<?php

namespace App\Services\Relay;

use App\Models\EnrollmentRequest;
use App\Models\ReportEvent;
use App\Services\BacklogAlerts;
use App\Services\CompanyLinks;
use App\Services\Enroll\Invitations;
use App\Services\Hubs;

/**
 * On a satellite: what its answer to the Sun's push hands up (round 3,
 * decision 52: the satellite never calls the Sun). Enrollment requests not
 * yet collected (with their sensitive values, which are deleted only when
 * the Sun's update says it has them) and console steps on reports not yet
 * seen back from the Sun.
 */
class Handup
{
    public const ENROLLMENTS = 100;

    /** One request as it travels to the Sun (a platform's enrollment, or seats from a console). */
    public static function request(EnrollmentRequest $r): array
    {
        return [
            'receipt' => $r->receipt,
            'order_id' => $r->order_id,
            'source' => $r->source,
            'platform' => $r->platform?->name ?? $r->console?->name,
            'purchaser' => $r->purchaser,
            'lines' => $r->lines,
            'results' => $r->results,
            'sensitive' => (object) $r->sensitiveValues(),
            'invitation_id' => $r->invitation_uid,
        ];
    }

    public function answer(): array
    {
        return [
            'enrollments' => EnrollmentRequest::with(['platform', 'console'])->whereNull('collected_at')->orderBy('id')->limit(self::ENROLLMENTS)->get()
                ->map(fn (EnrollmentRequest $r) => self::request($r))->all(),
            'report_events' => ReportEvent::with('report')->whereNull('sent_at')->orderBy('id')->limit(500)->get()
                ->map(fn (ReportEvent $e) => [
                    'uid' => $e->uid, 'report' => $e->report->uid, 'action' => $e->action,
                    'by' => $e->by, 'note' => $e->note, 'at' => $e->at->toIso8601ZuluString(),
                ])->all(),
            // Round 5: invitations written or changed here, until the Sun sends them back.
            'invitations' => Invitations::handup(),
            // Round 6: company links written here, until the Sun sends them back.
            'company_links' => CompanyLinks::handup(),
            // Round 10: range hubs kept here by consoles, until the Sun sends them back.
            'hubs' => Hubs::handup(),
            // Satellites pass their messages to the Sun; only the Sun reports (user, 2026-12-10).
            'alerts' => BacklogAlerts::handup(),
        ];
    }
}
