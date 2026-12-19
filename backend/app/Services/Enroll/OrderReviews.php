<?php

namespace App\Services\Enroll;

use App\Mail\ReviewAlertMail;
use App\Models\AuditEntry;
use App\Models\EnrollmentRequest;
use App\Models\OrderReview;
use App\Models\Report;
use App\Models\School;
use App\Models\Setting;
use App\Services\Seats;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Order review (user, 2026-12-19). Every platform order line either goes on
 * to the school or waits here for Command Center:
 *
 * - intake: the DMZ could not make a value right (after its best guess), or
 *   the line names a course, school or company it can't use;
 * - school: NexusLMS refused the line, with its reason.
 *
 * A review stays on the DMZ where the order arrived (its profile never goes
 * to other satellites); the Sun's refused_enrollment report points to it. It
 * closes when Command Center resubmits it, when the platform sends the same
 * student and course again (superseded), or when Command Center rejects it
 * with a reason. Kept sensitive values are deleted when it closes; one that
 * was wrong is never kept ("reenter").
 */
class OrderReviews
{
    public function __construct(private Reports $reports) {}

    /**
     * A held line at intake.
     *
     * @param  array  $line  the line without sensitive values (values as sent where they were wrong)
     * @param  array  $secret  sensitive values that passed
     * @param  array<string, string>  $sensitiveKeys  key => on_file|reenter
     */
    public static function open(EnrollmentRequest $r, int $index, string $stage, array $problems, array $line, array $secret, array $sensitiveKeys, array $adjusted = []): OrderReview
    {
        return OrderReview::create([
            'uid' => 'rvw_'.Str::lower((string) Str::ulid()),
            'enrollment_request_id' => $r->id,
            'line_index' => $index,
            'platform_id' => $r->platform_id,
            'school_id' => School::where('uid', $line['school_id'] ?? '')->value('id'),
            'company_id' => $line['company_id'] ?? null,
            'company_code' => $line['company_code'] ?? null,
            'order_id' => $r->order_id,
            'email' => isset($line['email']) && is_string($line['email']) ? mb_strtolower(trim($line['email'])) : null,
            'stage' => $stage,
            'problems' => array_values($problems),
            'line' => $line,
            'adjusted' => $adjusted === [] ? null : array_values($adjusted),
            'sensitive' => $secret === [] ? null : Crypt::encryptString(json_encode($secret)),
            'sensitive_keys' => $sensitiveKeys === [] ? null : $sensitiveKeys,
        ]);
    }

    /**
     * The Sun's news about a request (RequestUpdate): a line refused that
     * has no review yet was refused at the school (or by the Sun).
     */
    public static function fromUpdate(EnrollmentRequest $r, array $lines): void
    {
        if ($r->platform_id === null) {
            return; // a console's own request: answered to that console
        }
        $byIndex = collect($r->lines)->keyBy('index');
        $have = OrderReview::where('enrollment_request_id', $r->id)->pluck('line_index')->all();
        foreach ($lines as $l) {
            $i = (int) ($l['index'] ?? -1);
            $line = $byIndex->get($i);
            if (($l['status'] ?? '') !== 'refused' || ! $line || in_array($i, $have, true) || ! in_array($line['type'] ?? '', EnrollmentIntake::TYPES, true)) {
                continue;
            }
            // Sensitive values went to the school with the request and are not kept: they are entered again.
            $keys = array_fill_keys((array) ($line['sensitive_keys'] ?? []), 'reenter');
            $review = self::open($r, $i, 'school', [[
                'code' => $l['code'] ?? 'school_refused',
                'message' => $l['message'] ?? 'The school refused the enrollment.',
            ] + (isset($l['key']) ? ['key' => $l['key']] : [])], array_diff_key($line, ['sensitive_keys' => 1]), [], $keys);
            AuditEntry::record('order_review_opened', "review {$review->uid}", ['order_id' => $r->order_id, 'stage' => 'school', 'code' => $review->problems[0]['code']], 'school');
        }
    }

    /**
     * A platform sent the same student and course again and it was accepted
     * (user, 2026-12-19: reconcile once the order is resubmitted): the open
     * reviews for it close as superseded.
     */
    public function reconcile(EnrollmentRequest $r): int
    {
        if ($r->platform_id === null) {
            return 0;
        }
        // Accepted here, or already enrolled (an older request the Sun has answered).
        $accepted = collect($r->results)->whereIn('status', ['accepted', 'enrolled', 'extended', 'seats_added'])->pluck('index')->all();
        $closed = 0;
        foreach (collect($r->lines)->whereIn('index', $accepted) as $line) {
            $email = mb_strtolower(trim((string) ($line['email'] ?? '')));
            if ($email === '') {
                continue;
            }
            $schoolId = School::where('uid', $line['school_id'] ?? '')->value('id');
            $open = OrderReview::where('platform_id', $r->platform_id)->where('email', $email)->where('status', OrderReview::OPEN)
                ->where('enrollment_request_id', '!=', $r->id)->get()
                ->filter(fn (OrderReview $o) => $o->school_id === $schoolId && self::sameCourse($o->line, $line));
            foreach ($open as $o) {
                $this->close($o, 'superseded', $r->platform?->name ?? 'platform', "Sent again by the platform as {$r->receipt}.", $r->receipt);
                $closed++;
            }
        }

        return $closed;
    }

    /**
     * dmz:reviews:backfill: lines refused before order review existed get a
     * review (their sensitive values were never kept: entered again), and
     * those the platform has sent again since close at once.
     *
     * @return array{opened: int, superseded: int}
     */
    public function backfill(int $days, bool $dryRun = false): array
    {
        $opened = 0;
        $superseded = 0;
        $requests = EnrollmentRequest::with('platform')->whereNotNull('platform_id')->where('created_at', '>', now()->subDays($days))->orderBy('id')->get();
        foreach ($requests as $r) {
            $have = OrderReview::where('enrollment_request_id', $r->id)->pluck('line_index')->all();
            $lines = collect($r->lines)->keyBy('index');
            foreach ((array) $r->results as $res) {
                $i = (int) ($res['index'] ?? -1);
                $line = $lines->get($i);
                if (($res['status'] ?? '') !== 'refused' || ! $line || in_array($i, $have, true) || ! in_array($line['type'] ?? '', EnrollmentIntake::TYPES, true)) {
                    continue;
                }
                $opened++;
                if ($dryRun) {
                    continue;
                }
                $review = self::open($r, $i, ($res['code'] ?? '') === 'school_refused' ? 'school' : 'intake',
                    [array_intersect_key($res, array_flip(['code', 'message', 'key'])) + ['code' => 'refused', 'message' => 'Refused.']],
                    array_diff_key($line, ['sensitive_keys' => 1]), [], array_fill_keys((array) ($line['sensitive_keys'] ?? []), 'reenter'));
                AuditEntry::record('order_review_opened', "review {$review->uid}", ['order_id' => $r->order_id, 'stage' => $review->stage, 'backfill' => true], 'dmz:reviews:backfill');
                $later = EnrollmentRequest::with('platform')->where('platform_id', $r->platform_id)->where('id', '>', $r->id)->orderBy('id')->get();
                foreach ($later as $next) {
                    if ($this->reconcile($next) > 0) {
                        $superseded++;
                        break;
                    }
                }
            }
        }

        return ['opened' => $opened, 'superseded' => $superseded];
    }

    private static function sameCourse(array $a, array $b): bool
    {
        if (($a['type'] ?? null) !== ($b['type'] ?? null)) {
            return false;
        }
        if (isset($a['course_id'], $b['course_id'])) {
            return (int) $a['course_id'] === (int) $b['course_id'];
        }
        $code = fn ($l) => strtoupper(trim((string) ($l['course_code'] ?? '')));

        return $code($a) !== '' && $code($a) === $code($b) && strtolower((string) ($a['language'] ?? 'en')) === strtolower((string) ($b['language'] ?? 'en'));
    }

    /**
     * Resubmits a held line with changes (Command Center's console, or the
     * DMZ admin's Order reviews page): the line as received with these
     * values (null clears one; a sensitive value left out stays on file),
     * checked like any order line. Still wrong: 422 with every problem and
     * nothing sent. Right: a new order for the platform, and the review
     * closes as resubmitted.
     *
     * @return array{0: int, 1: array} status and the new order's receipt, or the error
     */
    public function resubmit(OrderReview $review, array $lineChanges, array $profileChanges, string $by, ?string $note = null): array
    {
        if (! $review->isOpen()) {
            return [409, ['error' => 'closed', 'status' => $review->status, 'receipt' => $review->new_receipt]];
        }
        if (! $review->platform) {
            return [409, ['error' => 'no_platform', 'message' => 'The platform that sent this order is no longer connected.']];
        }
        $line = array_intersect_key($review->line, array_flip(EnrollmentIntake::LINE_KEYS));
        foreach (array_intersect_key($lineChanges, array_flip(EnrollmentIntake::LINE_KEYS)) as $k => $v) {
            $line[$k] = $v;
        }
        $profile = (array) ($review->line['profile'] ?? []) + $review->sensitiveValues();
        foreach ($profileChanges as $k => $v) {
            if ($v === null) {
                unset($profile[(string) $k]);
            } else {
                $profile[(string) $k] = $v;
            }
        }
        $line['profile'] = $profile;
        $original = $review->request;
        $body = [
            'format_version' => '1',
            'order_id' => $review->order_id,
            'idempotency_key' => 'review:'.$review->uid,
            'source' => $original?->source,
            'purchaser' => $original?->purchaser,
            'line_items' => [$line],
        ];
        $note = trim((string) $note) ?: "Corrected by {$by}.";

        return DB::transaction(function () use ($review, $body, $by, $note, $original) {
            [$status, $answer] = app(EnrollmentIntake::class)->acceptFor($review->platform, $body, $by, $original?->invitation_uid);
            if ($status === 202) {
                $this->close($review, 'resubmitted', $by, mb_substr($note, 0, 5000), $answer['receipt']);
            }

            return [$status, $answer];
        });
    }

    /** Closes a review: its kept sensitive values go, and the Sun's report for the line is resolved. */
    public function close(OrderReview $o, string $status, string $by, string $note, ?string $receipt = null): void
    {
        $o->update([
            'status' => $status, 'resolved_by' => mb_substr($by, 0, 255), 'resolution' => mb_substr($note, 0, 5000),
            'resolved_at' => now(), 'new_receipt' => $receipt, 'sensitive' => null,
        ]);
        AuditEntry::record("order_review_{$status}", "review {$o->uid}", ['order_id' => $o->order_id, 'receipt' => $receipt, 'note' => mb_substr($note, 0, 500)], $by);
        $this->resolveReport($o);
    }

    /** The Sun's refused_enrollment report for a closed review's line, once it is here (also on its arrival). */
    public function resolveReport(OrderReview $o): void
    {
        if ($o->isOpen()) {
            return;
        }
        $receipt = $o->request?->receipt;
        $report = Report::where('kind', 'refused_enrollment')->where('status', 'open')
            ->where('details->receipt', $receipt)->get()
            ->first(fn (Report $rep) => (int) ($rep->details['index'] ?? -1) === $o->line_index);
        // Once: the Sun sends the report again until it has our step.
        if ($report && ! $report->events()->where('action', 'resolved')->exists()) {
            $label = ['resubmitted' => 'Resubmitted', 'superseded' => 'Sent again', 'rejected' => 'Rejected'][$o->status] ?? $o->status;
            $this->reports->event($report, 'resolved', $o->resolved_by, "{$label} (review {$o->uid}): {$o->resolution}", sent: ! Seats::isSatellite());
        }
    }

    /** What a line's result shows once it has a review (receipts and lookups). */
    public static function overlay(EnrollmentRequest $r, array $lines): array
    {
        $reviews = OrderReview::where('enrollment_request_id', $r->id)->get()->keyBy('line_index');
        if ($reviews->isEmpty()) {
            return $lines;
        }

        return array_map(function (array $l) use ($reviews) {
            $o = $reviews->get((int) ($l['index'] ?? -1));
            if (! $o) {
                return $l;
            }
            $base = ['index' => $l['index'], 'review' => $o->uid, 'problems' => $o->problems];

            return $base + match ($o->status) {
                'open' => ['status' => 'held', 'message' => 'Held for review at Command Center: '.self::summary($o->problems)] + ($o->problems[0] ?? []),
                'resubmitted' => ['status' => 'resubmitted', 'receipt' => $o->new_receipt, 'message' => 'Corrected and sent again by Command Center.'],
                'superseded' => ['status' => 'superseded', 'receipt' => $o->new_receipt, 'message' => 'Sent again by the platform.'],
                default => ['status' => 'rejected', 'message' => (string) $o->resolution],
            };
        }, $lines);
    }

    /** The request's status as a platform sees it, with its reviews. */
    public static function status(EnrollmentRequest $r, array $lines): string
    {
        if (! $r->finished() && $r->status !== 'held') {
            return $r->status; // its other lines are still on their way
        }
        $statuses = array_column($lines, 'status');
        if (in_array('held', $statuses, true)) {
            return array_diff($statuses, ['held', 'refused', 'resubmitted', 'superseded', 'rejected']) === [] ? 'held' : 'partial';
        }
        if (array_intersect($statuses, ['resubmitted', 'superseded', 'rejected']) !== [] && in_array($r->status, ['held', 'refused'], true)) {
            return 'reviewed';
        }

        return $r->status;
    }

    /** Setting: addresses told by email when lines go to review (on the Sun; none = off). */
    public const ALERT_TO = 'review_alert_to';

    /**
     * On the Sun: tells the addresses set with dmz:review-alerts about lines
     * that went to review, after the change commits. A satellite emails no
     * one (user, 2026-12-10): its lines reach the Sun's report on the push.
     *
     * @param  list<array{school_id?: ?int, course_id?: mixed, email?: ?string, message?: ?string}>  $lines
     */
    public static function alert(string $orderId, ?string $from, array $lines): void
    {
        $to = array_values(array_filter((array) Setting::get(self::ALERT_TO, [])));
        if ($to === [] || $lines === [] || Seats::isSatellite()) {
            return;
        }
        $rows = array_map(fn ($l) => [
            'school' => isset($l['school_id']) ? School::whereKey($l['school_id'])->value('name') : null,
            'course' => isset($l['course_id']) ? 'course '.$l['course_id'] : null,
            'email' => $l['email'] ?? null,
            'reason' => (string) ($l['message'] ?? 'No reason given.'),
        ], $lines);
        DB::afterCommit(function () use ($to, $orderId, $from, $rows) {
            foreach ($to as $email) {
                try {
                    Mail::to($email)->send(new ReviewAlertMail($orderId, $from, $rows));
                } catch (\Throwable $e) {
                    Log::warning("Review alert email failed: {$e->getMessage()}"); // the report still has it
                }
            }
        });
    }

    public static function summary(array $problems): string
    {
        return implode(' ', array_map(fn ($p) => (string) ($p['message'] ?? $p['code'] ?? ''), $problems));
    }
}
