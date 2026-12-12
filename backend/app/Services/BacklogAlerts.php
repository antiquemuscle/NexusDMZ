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
use App\Services\Relay\Heartbeat;
use App\Services\Relay\SunPush;
use Carbon\CarbonInterface;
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
 *
 * Satellites pass their messages to the Sun; the Sun is the only one able to
 * report (user, 2026-12-10). A satellite emails no one and sends no
 * reminders: its alert messages stay in its mailbox and are handed up to
 * the Sun, which keeps them marked with the satellite (fromSatellite). While
 * the Sun can't reach a satellite, the Sun's own "satellite unreachable"
 * alert is the one that reports.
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
        foreach (Alert::where('status', 'open')->whereNull('origin')->whereNotIn('subject_key', array_keys($found))->get() as $alert) {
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
        // Satellites (heartbeat, user 2026-12-10): levels come from the missed beats in a row against the
        // thresholds set on the Sun, not from days. A satellite that answers but refuses every push is
        // measured the same way, in beat-lengths since its last good push, while something waits for it.
        foreach (Satellite::where('status', 'active')->get() as $s) {
            $t = Heartbeat::thresholdsFor($s);
            $b = $this->push->backlog($s);
            $updates = InboundRequest::where('satellite_id', $s->id)->where('seq', '>', (int) $s->change_cursor)->count();
            $backlog = array_filter(['records' => $b['feed'], 'question versions' => $b['questions'], 'practical enrollments' => $b['practical'] ?? 0, 'enrollment updates' => $updates]);
            if ((int) $s->missed_beats >= $t['warning']) {
                $found["satellite:{$s->id}"] = ['kind' => 'satellite_unreachable', 'name' => $s->name.' ('.$s->url.')',
                    'since' => $s->heartbeat_at ?? $s->created_at, 'backlog' => $backlog + ['missed heartbeats in a row' => (int) $s->missed_beats],
                    'error' => $s->last_beat_error, 'level' => $s->missed_beats >= $t['critical'] ? 'critical' : 'warning'];

                continue;
            }
            $lastOk = $s->last_ok_at ?? $s->created_at;
            $beatsSince = intdiv((int) $lastOk->diffInSeconds(now()), Heartbeat::SECONDS);
            if ((int) $s->missed_beats === 0 && $s->last_error && $backlog && $beatsSince >= $t['warning']) { // it answers the heartbeat
                $found["satellite_push:{$s->id}"] = ['kind' => 'satellite_refusing', 'name' => $s->name.' ('.$s->url.')', 'since' => $lastOk,
                    'backlog' => $backlog, 'error' => $s->last_error, 'level' => $beatsSince >= $t['critical'] ? 'critical' : 'warning'];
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
        // A condition may bring its own level (the satellite heartbeat); otherwise days decide.
        $wanted = array_key_exists('level', $c) ? $c['level'] : ($days >= self::CRITICAL_DAYS ? 'critical' : ($days >= self::WARN_DAYS ? 'warning' : null));

        if ($wanted === 'critical' && $alert->level !== 'critical') {
            $alert->update(['level' => 'critical', 'critical_at' => now(), 'answered_at' => null, 'answered_by' => null]);
            AuditEntry::record('alert_critical', "alert {$alert->uid}", ['kind' => $alert->kind, 'subject' => $alert->subject_name, 'backlog' => $c['backlog']], 'NexusDMZ');

            return $this->send($alert, 'critical');
        }
        if ($wanted !== null && $alert->level === null) {
            $alert->update(['level' => 'warning', 'warned_at' => now()]);
            AuditEntry::record('alert_raised', "alert {$alert->uid}", ['kind' => $alert->kind, 'subject' => $alert->subject_name, 'backlog' => $c['backlog']], 'NexusDMZ');

            return $this->send($alert, 'alert');
        }
        if (Seats::isSun() && $alert->needsAnswer() && $alert->last_sent_at && $alert->last_sent_at->lte(now()->subHours(self::REMIND_HOURS)->addMinutes(5))) {
            return $this->send($alert, 'reminder');
        }

        return 0;
    }

    private function send(Alert $alert, string $type): int
    {
        $body = $this->text($alert, $type);
        if (Seats::isSatellite()) {
            // A satellite reports only through its Sun: kept here, handed up on the next push.
            AlertMessage::create(['alert_id' => $alert->id, 'type' => $type, 'by' => 'NexusDMZ', 'body' => $body."\n\nPassed to the Sun: a satellite reports only through its Sun.", 'emailed_to' => [], 'at' => now()]);
            $alert->update(['last_sent_at' => now()]);

            return 1;
        }
        // Admins whose level reads and answers alerts (user, 2026-12-10).
        $to = User::all()->filter(fn (User $u) => $u->allows('sun.alerts.change'))->pluck('email')->values()->all();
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
        $beats = (int) (($alert->backlog ?? [])['missed heartbeats in a row'] ?? 0);
        $what = match ($alert->kind) {
            'satellite_unreachable' => "The satellite {$alert->subject_name} has not answered the Sun's heartbeat since {$alert->offline_since->toDayDateTimeString()} UTC ({$beats} beats in a row, one every ".Heartbeat::SECONDS.' seconds).',
            'satellite_refusing' => "The satellite {$alert->subject_name} answers the heartbeat but has refused the Sun's pushes since {$alert->offline_since->toDayDateTimeString()} UTC.",
            'school_not_cycling' => "The school {$alert->subject_name} has not collected what waits for it at the Sun since {$alert->offline_since->toDayDateTimeString()} UTC.",
            default => "This satellite has had no push from the Sun since {$alert->offline_since->toDayDateTimeString()} UTC.",
        };
        $backlog = collect($alert->backlog ?? [])->map(fn ($n, $k) => "{$n} {$k}")->implode(', ');
        $for = in_array($alert->kind, ['satellite_unreachable', 'satellite_refusing'], true)
            ? 'since '.$alert->offline_since->diffForHumans(now(), CarbonInterface::DIFF_ABSOLUTE)
            : "for {$days} days";
        $lead = match ($type) {
            'critical' => "CRITICAL: offline {$for}.",
            'reminder' => ($alert->level === 'critical' ? 'CRITICAL, not yet answered' : 'Not yet answered').": offline {$for}.",
            default => "Offline {$for}.",
        };

        return trim("{$lead}\n\n{$what}\nWaiting: {$backlog}.".($alert->last_error ? "\nLast error: ".Str::limit($alert->last_error, 300) : '')
            ."\n\nNothing is lost: the data waits and is sent when the connection is back. Sensitive values wait with it, encrypted.");
    }

    /**
     * A satellite's alert messages not yet at the Sun (each sent again for 10
     * minutes, the Sun keeps it once by its ID).
     *
     * @return list<array<string, mixed>>
     */
    public static function handup(): array
    {
        $messages = AlertMessage::with('alert')->whereHas('alert', fn ($q) => $q->whereNull('origin'))
            ->where(fn ($q) => $q->whereNull('handed_up_at')->orWhere('handed_up_at', '>', now()->subMinutes(10)))
            ->orderBy('id')->limit(200)->get();
        AlertMessage::whereIn('id', $messages->whereNull('handed_up_at')->pluck('id'))->update(['handed_up_at' => now()]);

        return $messages->map(fn (AlertMessage $m) => [
            'uid' => $m->uid, 'type' => $m->type, 'by' => $m->by, 'body' => $m->body, 'at' => $m->at->toIso8601ZuluString(),
            'alert' => [
                'uid' => $m->alert->uid, 'kind' => $m->alert->kind, 'subject_name' => $m->alert->subject_name, 'status' => $m->alert->status,
                'level' => $m->alert->level, 'offline_since' => $m->alert->offline_since->toIso8601ZuluString(), 'backlog' => $m->alert->backlog,
                'last_error' => $m->alert->last_error, 'cleared_at' => $m->alert->cleared_at?->toIso8601ZuluString(),
            ],
        ])->values()->all();
    }

    /** At the Sun: a satellite's alert messages, kept once each in the Sun's mailbox, marked with the satellite. */
    public function fromSatellite(Satellite $satellite, array $items): void
    {
        foreach ($items as $item) {
            if (empty($item['uid']) || empty($item['alert']['uid']) || AlertMessage::where('uid', $item['uid'])->exists()) {
                continue;
            }
            DB::transaction(function () use ($satellite, $item) {
                $a = $item['alert'];
                $alert = Alert::updateOrCreate(['subject_key' => "from:{$satellite->id}:{$a['uid']}"], [
                    'uid' => Alert::where('subject_key', "from:{$satellite->id}:{$a['uid']}")->value('uid') ?? 'alr_'.Str::lower((string) Str::ulid()),
                    'origin' => $satellite->name, 'kind' => (string) ($a['kind'] ?? 'sun_silent'),
                    'subject_name' => $satellite->name.': '.($a['subject_name'] ?? ''), 'status' => $a['status'] ?? 'open', 'level' => $a['level'] ?? null,
                    'offline_since' => Carbon::parse($a['offline_since']), 'backlog' => $a['backlog'] ?? null, 'last_error' => $a['last_error'] ?? null,
                    'cleared_at' => isset($a['cleared_at']) ? Carbon::parse($a['cleared_at']) : null,
                ]);
                AlertMessage::create(['alert_id' => $alert->id, 'uid' => $item['uid'], 'type' => (string) $item['type'], 'by' => "{$satellite->name} ({$item['by']})",
                    'body' => (string) $item['body'], 'at' => Carbon::parse($item['at'])]);
                AuditEntry::record('alert_from_satellite', "alert {$alert->uid}", ['satellite' => $satellite->name, 'type' => $item['type'], 'kind' => $alert->kind], 'NexusDMZ');
            });
        }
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
