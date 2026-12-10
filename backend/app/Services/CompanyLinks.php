<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\CompanyLink;
use App\Models\Event;
use App\Models\Group;
use App\Models\GroupSeat;
use App\Models\Person;
use App\Models\Satellite;
use App\Models\School;
use App\Support\Seq;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Company links (round 6, intent/32 decisions 94, 106): LEXaiNOVA links a
 * company to a NexusLMS group or to a student, from a console it is
 * allowed to (or the DMZ manager's command on the Sun). Written where it
 * is made, handed up to the Sun, kept there and passed to every satellite
 * carrying the school or company, the newest state winning, like
 * invitations.
 *
 * - A group link gives the group that company at the Sun (it stays when
 *   NexusLMS sends the group again); removing it goes back to NexusLMS's.
 * - A student link lets the company see the student's records that have
 *   no company, as a student's own permission does (decision 17).
 */
class CompanyLinks
{
    public function __construct(private Feed $feed) {}

    /** @return array{0: CompanyLink, 1: bool} the link, and whether it is new */
    public function write(string $kind, ?School $school, ?int $lmsGroupId, ?string $dmzId, string $companyId, string $by, ?string $console, ?string $note): array
    {
        return DB::transaction(function () use ($kind, $school, $lmsGroupId, $dmzId, $companyId, $by, $console, $note) {
            $same = CompanyLink::where('kind', $kind)->where('status', 'active')->where('company_id', $companyId)
                ->when($kind === 'group', fn ($q) => $q->where('school_id', $school?->id)->where('lms_group_id', $lmsGroupId), fn ($q) => $q->where('dmz_id', $dmzId))
                ->first();
            if ($same) {
                return [$same, false];
            }
            // A group has one company: a new group link replaces the one before.
            if ($kind === 'group') {
                foreach (CompanyLink::where('kind', 'group')->where('status', 'active')->where('school_id', $school?->id)->where('lms_group_id', $lmsGroupId)->get() as $old) {
                    $this->end($old, $by, 'Replaced by a link to '.$companyId, false);
                }
            }
            $link = CompanyLink::create([
                'uid' => 'lnk_'.Str::lower((string) Str::ulid()), 'kind' => $kind, 'school_id' => $school?->id,
                'lms_group_id' => $lmsGroupId, 'dmz_id' => $dmzId, 'company_id' => $companyId, 'status' => 'active',
                'console' => $console, 'origin' => Enroll\Invitations::here(), 'created_by' => $by, 'note' => $note,
                'state_at' => now(), 'pending_handup' => ! Seats::isSun(), 'seq' => Seq::next(),
            ]);
            AuditEntry::record('company_linked', $this->target($link), ['link' => $link->uid, 'company_id' => $companyId, 'note' => $note], $console ? "console {$console} for {$by}" : $by);
            $this->applyHere($link);

            return [$link, true];
        });
    }

    public function remove(CompanyLink $link, string $by, string $reason, ?string $console = null): CompanyLink
    {
        return DB::transaction(function () use ($link, $by, $reason, $console) {
            $this->end($link, $by, $reason, true, $console);

            return $link->fresh();
        });
    }

    private function end(CompanyLink $link, string $by, string $reason, bool $apply, ?string $console = null): void
    {
        $link->update(['status' => 'removed', 'removed_by' => $by, 'removed_reason' => $reason, 'removed_at' => now(), 'state_at' => now(),
            'pending_handup' => ! Seats::isSun(), 'seq' => Seq::next()]);
        AuditEntry::record('company_link_removed', $this->target($link), ['link' => $link->uid, 'company_id' => $link->company_id, 'reason' => $reason], $console ? "console {$console} for {$by}" : $by);
        if ($apply) {
            $this->applyHere($link);
        }
    }

    /** On the Sun: a group link gives the group its company and tells the satellites through the feed. */
    private function applyHere(CompanyLink $link): void
    {
        if ($link->kind !== 'group' || ! Seats::isSun()) {
            return;
        }
        $group = Group::where('school_id', $link->school_id)->where('lms_group_id', $link->lms_group_id)->first();
        if (! $group) {
            return;
        }
        $active = CompanyLink::where('kind', 'group')->where('status', 'active')->where('school_id', $link->school_id)
            ->where('lms_group_id', $link->lms_group_id)->latest('state_at')->first();
        if ($active) {
            $group->update(['company_id' => $active->company_id, 'company_source' => 'dmz']);
        } else {
            // Back to the company NexusLMS last sent for the group.
            $fromLms = Event::where('school_id', $link->school_id)->whereIn('type', ['group.updated', 'group.joined'])
                ->whereRaw("(payload->>'lms_group_id')::bigint = ?", [$link->lms_group_id])->latest('occurred_at')->first()?->payload['company_id'] ?? null;
            $group->update(['company_id' => $fromLms, 'company_source' => 'lms']);
        }
        $group->refresh();
        $seats = GroupSeat::where('group_id', $group->id)->orderBy('lms_course_id')->get()
            ->map(fn ($r) => $r->only(['lms_course_id', 'course_code', 'course_title', 'total', 'used', 'remaining', 'owed']) + ['counted_at' => $r->counted_at?->toIso8601ZuluString()])->all();
        $this->feed->append($group->school_id, 'group.linked', null, $group->company_id, [
            'lms_group_id' => (int) $group->lms_group_id, 'company_id' => $group->company_id, 'company_source' => $group->company_source,
            'name' => $group->name, 'sharing' => $group->sharing, 'status' => $group->status, 'managers' => $group->managers, 'seats' => $seats,
        ], now());
    }

    private function target(CompanyLink $link): string
    {
        return $link->kind === 'group'
            ? "group {$link->lms_group_id} at ".($link->school?->uid ?? '?')
            : "student {$link->dmz_id}";
    }

    public static function handup(): array
    {
        return CompanyLink::with('school')->where('pending_handup', true)->orderBy('id')->limit(500)->get()->map(fn ($l) => self::state($l))->all();
    }

    /** On the Sun: links a satellite handed up. The newest state wins; the Sun tells the satellites again. */
    public function fromSatellite(Satellite $satellite, array $items): void
    {
        foreach ($items as $item) {
            DB::transaction(function () use ($satellite, $item) {
                $link = CompanyLink::where('uid', $item['uid'])->lockForUpdate()->first();
                if ($link && $link->state_at->gt(Carbon::parse($item['state_at']))) {
                    $link->update(['seq' => Seq::next()]);

                    return;
                }
                $link ??= new CompanyLink(['uid' => $item['uid']]);
                $link->fill(self::fields($item) + ['origin' => $item['origin'] ?? $satellite->name, 'pending_handup' => false, 'seq' => Seq::next()])->save();
                if ($link->kind === 'group' && $link->status === 'active') {
                    // A group has one company: any other active link for it ends.
                    CompanyLink::where('kind', 'group')->where('status', 'active')->where('id', '!=', $link->id)
                        ->where('school_id', $link->school_id)->where('lms_group_id', $link->lms_group_id)
                        ->update(['status' => 'removed', 'removed_by' => $link->created_by, 'removed_reason' => 'Replaced by a link to '.$link->company_id,
                            'removed_at' => now(), 'state_at' => now(), 'seq' => Seq::next()]);
                }
                $this->applyHere($link);
            });
        }
    }

    /** On a satellite: a link as the Sun holds it. */
    public static function fromSun(array $item): void
    {
        $link = CompanyLink::where('uid', $item['uid'])->lockForUpdate()->first();
        if ($link && $link->state_at->gt(Carbon::parse($item['state_at']))) {
            return; // changed here since: our hand-up brings it to the Sun
        }
        $link ??= new CompanyLink(['uid' => $item['uid']]);
        $link->fill(self::fields($item) + ['origin' => $item['origin'] ?? null, 'pending_handup' => false])->save();
    }

    public static function state(CompanyLink $l): array
    {
        return [
            'uid' => $l->uid, 'kind' => $l->kind, 'school' => $l->school ? ['uid' => $l->school->uid, 'name' => $l->school->name] : null,
            'lms_group_id' => $l->lms_group_id ? (int) $l->lms_group_id : null, 'dmz_id' => $l->dmz_id, 'company_id' => $l->company_id,
            'status' => $l->status, 'console' => $l->console, 'origin' => $l->origin, 'created_by' => $l->created_by, 'note' => $l->note,
            'removed_by' => $l->removed_by, 'removed_reason' => $l->removed_reason, 'removed_at' => $l->removed_at?->toIso8601ZuluString(),
            'created_at' => $l->created_at?->toIso8601ZuluString(), 'state_at' => $l->state_at->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    private static function fields(array $item): array
    {
        $school = null;
        if (! empty($item['school']['uid'])) {
            $school = School::firstOrCreate(['uid' => $item['school']['uid']], ['name' => $item['school']['name'] ?? $item['school']['uid'], 'via_sun' => true]);
        }

        return [
            'kind' => $item['kind'], 'school_id' => $school?->id, 'lms_group_id' => $item['lms_group_id'] ?? null,
            'dmz_id' => $item['dmz_id'] ?? null, 'company_id' => $item['company_id'], 'status' => $item['status'],
            'console' => $item['console'] ?? null, 'created_by' => $item['created_by'] ?? null, 'note' => $item['note'] ?? null,
            'removed_by' => $item['removed_by'] ?? null, 'removed_reason' => $item['removed_reason'] ?? null,
            'removed_at' => $item['removed_at'] ?? null, 'state_at' => Carbon::parse($item['state_at']),
        ];
    }

    /** The data a console reads. */
    public static function data(CompanyLink $l): array
    {
        $s = self::state($l);
        unset($s['state_at']);
        $s['school'] = $l->school?->uid;
        $s['dmz_student_id'] = $s['dmz_id'];
        unset($s['dmz_id']);
        $s['link_id'] = $s['uid'];
        unset($s['uid']);

        return $s;
    }

    /** Whether the person exists here (a student link needs a known student). */
    public static function knownStudent(string $dmzId): bool
    {
        return Person::where('dmz_id', $dmzId)->exists();
    }
}
