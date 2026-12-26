<?php

namespace App\Services\Enroll;

use App\Models\EnrollmentRequest;
use App\Services\ConsoleCertificateFields;
use App\Services\Seats;

/**
 * The Sun's news about a request written here (round 3 stages 3, 5): its
 * status and each line's result. A satellite hears it on the Sun's push;
 * the Sun applies it to a request written on itself (round 6).
 */
class RequestUpdate
{
    public static function apply(array $item): void
    {
        $r = EnrollmentRequest::where('receipt', $item['receipt'])->lockForUpdate()->first();
        if (! $r) {
            return;
        }
        $status = $item['status'];
        $r->fill([
            'status' => $status,
            'results' => $item['lines'],
            'sensitive' => null, // the Sun has it now (decision 64)
            'collected_at' => $r->collected_at ?? now(),
            'at_school_at' => $r->at_school_at ?? (in_array($status, ['at_school', 'completed', 'partial'], true) ? now() : null),
            'completed_at' => $r->completed_at ?? (in_array($status, EnrollmentRequest::FINISHED, true) ? now() : null),
        ])->save();
        // A line the school (or the Sun) refused goes to review (user, 2026-12-19).
        OrderReviews::fromUpdate($r, $item['lines']);
        Invitations::orderUpdated($r->invitation_uid, $status);
        Seats::results($r, $item['lines']);
        // Certificate fields (2026-12-26): kept encrypted apart from the results, once.
        ConsoleCertificateFields::keep($r, (array) ($item['released'] ?? []));
    }
}
