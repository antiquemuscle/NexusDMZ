<?php

namespace App\Services;

use App\Mail\BacklogAlertMail;
use App\Models\Alert;
use App\Models\AlertMessage;
use App\Models\AuditEntry;
use App\Models\EnrollmentRequest;
use App\Models\InboundRequest;
use App\Models\InboxItem;
use App\Models\ReportEvent;
use App\Models\Satellite;
use App\Models\School;
use App\Models\SunKey;
use App\Models\User;
use App\Services\Relay\SunPush;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;

/**
 * Backlog alerts (user, 2026-12-09). An offline hop with something waiting
 * for it is a backlog event:
 *
 * - on a Sun: a satellite its pushes can't reach; a school that has stopped
 *   collecting what waits for it;
 * - on a satellite: no push from the Sun while enrollments or console steps
 *   wait to go up (a satellite never calls the Sun, so it can only notice).
 *
 * Day 3: an alert. Day 7: a critical alert. Each goes to the Alerts mailbox
 * and by email to every DMZ manager, with a daily reminder until an admin
 * answers (an answer covers its level; the critical alert needs its own).
 * When the condition clears, reminders stop and the event is archived. Every
 * step is in the audit log.
 */
class BacklogAlerts
{
    public const WARN_DAYS = 3;

    public const CRITICAL_DAYS = 7;

    public const REMIND_HOURS = 24;

    public function __construct(private SunPush $push) {}

    /** @return array{watching: int, sent: int, archived: int} */
    public function check(): array
    {
        $found = $this->conditions();
        $sent = 0;
        foreach ($found as $key => $c) {
            $sent += $this->track($key, $c);
        }
        $archived = 0;
        foreach (Alert::where('status', 'open')->whereNotIn('subject_key', array_keys($found))->get() as $alert) {
            $this->archive($alert);
            $archived++;
        }

        return ['watching' => count($found), 'sent' => $sent, 'archived' => $archived];
    }

    /**
     * Every offline hop with a backlog right now.
     *
     * @return array<string, array{kind: string, name: string, since: Carbon, backlog: array, error: ?string}>
     */
    public function conditions(): array
    {
        $found = [];
        // A satellite counts as offline once it has gone a few of its own intervals without a good push.
        foreach (Satellite::where('status', 'active')->get() as $s) {
            $grace = now()->subSeconds(max(300, 5 * (int) $s->push_seconds));
            $lastOk = $s->last_ok_at ?? $s->created_at;
            if ($lastOk->gt($grace)) {
                continue;
            }
            $b = $this->push->backlog($s);
            $updates = InboundRequest::where('satellite_id', $s->id)->where('seq', '>', (int) $s->change_cursor)->count();
            $backlog = array_filter(['records' => $b['feed'], 'question versions' => $b['questions'], 'enrollment updates' => $updates]);
            if ($backlog) {
                $found["satellite:{$s->id}"] = ['kind' => 'satellite_unreachable', 'name' => $s->name.' ('.$s->url.')', 'since' => $lastOk, 'backlog' => $backlog, 'error' => $s->last_error];
            }
        }
        // A school with items waiting for it and no collection since.
        $oldest = InboxItem::whereIn('status', ['waiting', 'at_school'])->groupBy('school_id')
            ->selectRaw('school_id, min(created_at) as oldest, count(*) as n')->get()->keyBy('school_id');
        foreach ($oldest as $schoolId => $row) {
            $school = School::find($schoolId);
            $since = $school->last_cycle_at && $school->last_cycle_at->gt(Carbon::parse($row->oldest)) ? $school->last_cycle_at : Carbon::parse($row->oldest);
            if ($school->last_cycle_at && $school->last_cycle_at->gt(now()->subMinutes(30))) {
                continue; // collecting: the items are only waiting for its answer
            }
            $found["school:{$schoolId}"] = ['kind' => 'school_not_cycling', 'name' => $school->name, 'since' => $since, 'backlog' => ['enrollment requests' => (int) $row->n], 'error' => null];
        }
        // On a satellite: nothing from the Sun while things wait to go up.
        if (SunKey::exists()) {
            $last = SunKey::max('last_used_at');
            $since = $last ? Carbon::parse($last) : SunKey::min('created_at');
            $since = $since instanceof Carbon ? $since : Carbon::parse($since);
            $backlog = array_filter([
                'enrollment requests' => EnrollmentRequest::whereNull('collected_at')->count(),
                'console report steps' => ReportEvent::whereNull('sent_at')->count(),
            ]);
            if ($backlog && $since->lt(now()->subMinutes(30))) {
                $found['sun'] = ['kind' => 'sun_silent', 'name' => 'The Sun DMZ', 'since' => $since, 'backlog' => $backlog, 'error' => null];
            }
        }

        return $found;
    }

    /** One condition: opened, escalated, reminded. @return int messages sent */
    private function track(string $key, array $c): int
    {
        $alert = Alert::where('status', 'open')->where('subject_key', $key)->first()
            ?? Alert::create(['uid' => 'alr_'.Str::lower((string) Str::ulid()), 'kind' => $c['kind'], 'subject_key' => $key,
                'subject_name' => $c['name'], 'offline_since' => $c['since']]);
        $alert->fill(['subject_name' => $c['name'], 'backlog' => $c['backlog'], 'last_error' => $c['error']])->save();
        $days = $alert->offline_since->diffInDays(now());

        if ($days >= self::CRITICAL_DAYS && $alert->level !== 'critical') {
            $alert->update(['level' => 'critical', 'critical_at' => now(), 'answered_at' => null, 'answered_by' => null]);
            AuditEntry::record('alert_critical', "alert {$alert->uid}", ['kind' => $alert->kind, 'subject' => $alert->subject_name, 'backlog' => $c['backlog']], 'NexusDMZ');

            return $this->send($alert, 'critical');
        }
        if ($days >= self::WARN_DAYS && $alert->level === null) {
            $alert->update(['level' => 'warning', 'warned_at' => now()]);
            AuditEntry::record('alert_raised', "alert {$alert->uid}", ['kind' => $alert->kind, 'subject' => $alert->subject_name, 'backlog' => $c['backlog']], 'NexusDMZ');

            return $this->send($alert, 'alert');
        }
        if ($alert->needsAnswer() && $alert->last_sent_at && $alert->last_sent_at->lte(now()->subHours(self::REMIND_HOURS)->addMinutes(5))) {
            return $this->send($alert, 'reminder');
        }

        return 0;
    }

    private function send(Alert $alert, string $type): int
    {
        $body = $this->text($alert, $type);
        $to = User::where('role', '!=', 'auditor')->orWhereNull('role')->pluck('email')->all();
        foreach ($to as $email) {
            try {
                Mail::to($email)->send(new BacklogAlertMail($alert, $type, $body));
            } catch (\Throwable $e) {
                Log::warning("Backlog alert email to an admin failed: {$e->getMessage()}"); // the mailbox still has it
            }
        }
        AlertMessage::create(['alert_id' => $alert->id, 'type' => $type, 'by' => 'NexusDMZ', 'body' => $body, 'emailed_to' => $to, 'at' => now()]);
        $alert->update(['last_sent_at' => now()]);

        return 1;
    }

    public function text(Alert $alert, string $type): string
    {
        $days = $alert->offline_since->diffInDays(now());
        $what = match ($alert->kind) {
            'satellite_unreachable' => "The Sun has not reached the satellite {$alert->subject_name} since {$alert->offline_since->toDayDateTimeString()} UTC.",
            'school_not_cycling' => "The school {$alert->subject_name} has not collected what waits for it at the Sun since {$alert->offline_since->toDayDateTimeString()} UTC.",
            default => "This satellite has had no push from the Sun since {$alert->offline_since->toDayDateTimeString()} UTC.",
        };
        $backlog = collect($alert->backlog ?? [])->map(fn ($n, $k) => "{$n} {$k}")->implode(', ');
        $lead = match ($type) {
            'critical' => "CRITICAL: offline for {$days} days.",
            'reminder' => ($alert->level === 'critical' ? 'CRITICAL, not yet answered' : 'Not yet answered').": offline for {$days} days.",
            default => "Offline for {$days} days.",
        };

        return trim("{$lead}\n\n{$what}\nWaiting: {$backlog}.".($alert->last_error ? "\nLast error: ".Str::limit($alert->last_error, 300) : '')
            ."\n\nNothing is lost: the data waits and is sent when the connection is back. Sensitive values wait with it, encrypted.");
    }

    /** An admin's answer: required text; stops reminders at the current level. */
    public function answer(Alert $alert, User $by, string $text): void
    {
        DB::transaction(function () use ($alert, $by, $text) {
            AlertMessage::create(['alert_id' => $alert->id, 'type' => 'answer', 'by' => $by->email, 'body' => $text, 'at' => now()]);
            if ($alert->status === 'open' && $alert->level !== null) {
                $alert->update(['answered_at' => now(), 'answered_by' => $by->email]);
            }
            AuditEntry::record('alert_answered', "alert {$alert->uid}", ['level' => $alert->level, 'answer' => Str::limit($text, 500)]);
        });
    }

    private function archive(Alert $alert): void
    {
        DB::transaction(function () use ($alert) {
            $alert->update(['status' => 'archived', 'cleared_at' => now()]);
            AlertMessage::create(['alert_id' => $alert->id, 'type' => 'cleared', 'by' => 'NexusDMZ', 'body' => 'The connection is back and the backlog is moving: reminders stopped, event archived.', 'at' => now()]);
            AuditEntry::record('alert_archived', "alert {$alert->uid}", [
                'kind' => $alert->kind, 'subject' => $alert->subject_name, 'offline_since' => $alert->offline_since->toIso8601ZuluString(),
                'level' => $alert->level, 'answered_by' => $alert->answered_by,
                'messages' => $alert->messages()->get(['type', 'by', 'at'])->map(fn ($m) => $m->type.' '.$m->by.' '.$m->at->toIso8601ZuluString())->all(),
            ], 'NexusDMZ');
        });
    }
}
