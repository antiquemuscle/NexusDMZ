<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\Hub;
use App\Models\Satellite;
use App\Models\Setting;
use App\Services\Enroll\Invitations;
use App\Support\Seq;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * Range hubs by company code (intent/32 round 10, decisions 126-140, user
 * 2026-12-13).
 *
 * - A company's list is the active hubs with its code. The LEXaiNOVA
 *   console keeps it in the company's satellite (decision 138); a console
 *   changes only codes the satellite is designated to.
 * - Written where it is made, handed up to the Sun (decision 52), kept
 *   there and passed down to the satellites designated to the code, the
 *   newest state winning, like company links.
 * - RETAIL is the Sun's default list (decision 140): for students with no
 *   company code and for a code with no list. Kept by the DMZ administrator
 *   on the Sun; every satellite receives it.
 * - NexusLMS collects the lists from the Sun; the instructor DMZ receives
 *   every hub on the practical push (decisions 132-133).
 */
class Hubs
{
    /** Where a satellite keeps the codes the Sun says it is designated to. */
    public const DESIGNATION = 'company_codes';

    /** Normalize a code: 3 letters upper-cased, or RETAIL. */
    public static function code(?string $code): ?string
    {
        $code = strtoupper(trim((string) $code));

        return $code === Hub::RETAIL || preg_match('/^[A-Z]{3}$/', $code) ? $code : null;
    }

    /** On a satellite: the codes it is designated to (null: none set, every code). @return list<string>|null */
    public static function designation(): ?array
    {
        $codes = Setting::get(self::DESIGNATION);

        return is_array($codes) ? array_values($codes) : null;
    }

    /**
     * Whether a hub on this list may be written here: on the Sun, any list;
     * on a satellite, only a code it is designated to (never RETAIL).
     */
    public static function writableHere(string $code): bool
    {
        if (Seats::isSun()) {
            return true;
        }
        $codes = self::designation();

        return $code !== Hub::RETAIL && $codes !== null && in_array($code, $codes, true);
    }

    /** @param array{name: string, town?: ?string, kind?: string, address?: ?string, msa_reference?: ?string, note?: ?string} $d */
    public function create(string $code, array $d, string $by, ?string $console = null): Hub
    {
        return DB::transaction(function () use ($code, $d, $by, $console) {
            $hub = Hub::create([
                'uid' => 'hub_'.Str::lower((string) Str::ulid()), 'company_code' => $code, 'name' => trim($d['name']),
                'town' => isset($d['town']) ? trim($d['town']) : null, 'kind' => $d['kind'] ?? 'local', 'address' => $d['address'] ?? null, 'msa_reference' => $d['msa_reference'] ?? null,
                'note' => $d['note'] ?? null, 'status' => 'active', 'console' => $console, 'origin' => Invitations::here(),
                'created_by' => $by, 'state_at' => now(), 'pending_handup' => ! Seats::isSun(), 'seq' => Seq::next(),
            ]);
            AuditEntry::record('hub_added', "hub {$hub->uid}", ['code' => $code, 'name' => $hub->name, 'town' => $hub->town, 'kind' => $hub->kind, 'msa_reference' => $hub->msa_reference], self::who($by, $console));

            return $hub;
        });
    }

    /** Change a hub's details (its code never changes). */
    public function update(Hub $hub, array $d, string $by, ?string $console = null): Hub
    {
        return DB::transaction(function () use ($hub, $d, $by, $console) {
            $before = $hub->only(['name', 'town', 'kind', 'address', 'msa_reference', 'note']);
            $hub->fill(array_intersect_key($d, $before));
            if (! $hub->isDirty()) {
                return $hub;
            }
            $hub->fill(['changed_by' => $by, 'state_at' => now(), 'pending_handup' => ! Seats::isSun(), 'seq' => Seq::next()])->save();
            AuditEntry::record('hub_changed', "hub {$hub->uid}", ['code' => $hub->company_code, 'before' => $before, 'after' => $hub->only(array_keys($before))], self::who($by, $console));

            return $hub;
        });
    }

    /** The company drops the hub (decision 134): it leaves students' open choices (no email; the company decides). */
    public function remove(Hub $hub, string $by, string $reason, ?string $console = null): Hub
    {
        return DB::transaction(function () use ($hub, $by, $reason, $console) {
            $hub->update(['status' => 'removed', 'removed_by' => $by, 'removed_reason' => $reason, 'removed_at' => now(),
                'state_at' => now(), 'pending_handup' => ! Seats::isSun(), 'seq' => Seq::next()]);
            AuditEntry::record('hub_removed', "hub {$hub->uid}", ['code' => $hub->company_code, 'name' => $hub->name, 'town' => $hub->town, 'reason' => $reason], self::who($by, $console));

            return $hub;
        });
    }

    /** Another active hub on the same list already has this facility name in this town. */
    public static function nameTaken(string $code, string $name, ?string $town, ?int $except = null): bool
    {
        return Hub::where('company_code', $code)->where('status', 'active')->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])
            ->whereRaw("lower(coalesce(town, '')) = ?", [mb_strtolower(trim((string) $town))])
            ->when($except, fn ($q) => $q->where('id', '!=', $except))->exists();
    }

    private static function who(string $by, ?string $console): string
    {
        return $console ? "console {$console} for {$by}" : $by;
    }

    /** On a satellite: hubs written here, until the Sun sends them back. */
    public static function handup(): array
    {
        return Hub::where('pending_handup', true)->orderBy('id')->limit(500)->get()->map(fn (Hub $h) => self::state($h))->all();
    }

    /**
     * On the Sun: hubs a satellite handed up. Only codes the Sun designated
     * the satellite to are taken (never RETAIL); the newest state wins and
     * the Sun tells the satellites again.
     *
     * @return int hubs taken
     */
    public function fromSatellite(Satellite $satellite, array $items): int
    {
        $taken = 0;
        foreach ($items as $item) {
            $code = self::code($item['company_code'] ?? null);
            if (! is_array($item) || ! is_string($item['uid'] ?? null) || ! $code || $code === Hub::RETAIL
                || $satellite->company_codes === null || ! in_array($code, $satellite->company_codes, true)) {
                AuditEntry::record('hub_refused', 'hub '.(is_array($item) ? ($item['uid'] ?? '?') : '?'),
                    ['code' => is_array($item) ? ($item['company_code'] ?? null) : null, 'from' => $satellite->name, 'reason' => 'The satellite is not designated to this code.'], 'the Sun');

                continue;
            }
            DB::transaction(function () use ($satellite, $item, $code, &$taken) {
                $hub = Hub::where('uid', $item['uid'])->lockForUpdate()->first();
                if ($hub && $hub->company_code !== $code) {
                    return; // a hub never changes list
                }
                if ($hub && $hub->state_at->gt(Carbon::parse($item['state_at']))) {
                    $hub->update(['seq' => Seq::next()]); // ours is newer: the satellite gets it back

                    return;
                }
                $hub ??= new Hub(['uid' => $item['uid']]);
                $hub->fill(self::fields($item) + ['origin' => $item['origin'] ?? $satellite->name, 'pending_handup' => false, 'seq' => Seq::next()])->save();
                $taken++;
            });
        }

        return $taken;
    }

    /** On a satellite: a hub as the Sun holds it. */
    public static function fromSun(array $item): void
    {
        $hub = Hub::where('uid', $item['uid'])->lockForUpdate()->first();
        if ($hub && $hub->pending_handup && $hub->state_at->gt(Carbon::parse($item['state_at']))) {
            return; // changed here since: our hand-up brings it to the Sun
        }
        $hub ??= new Hub(['uid' => $item['uid']]);
        $hub->fill(self::fields($item) + ['origin' => $item['origin'] ?? null, 'pending_handup' => false])->save();
    }

    public static function state(Hub $h): array
    {
        return [
            'uid' => $h->uid, 'company_code' => $h->company_code, 'name' => $h->name, 'town' => $h->town, 'kind' => $h->kind, 'address' => $h->address,
            'msa_reference' => $h->msa_reference, 'note' => $h->note, 'status' => $h->status, 'console' => $h->console, 'origin' => $h->origin,
            'created_by' => $h->created_by, 'changed_by' => $h->changed_by, 'removed_by' => $h->removed_by, 'removed_reason' => $h->removed_reason,
            'removed_at' => $h->removed_at?->toIso8601ZuluString(), 'created_at' => $h->created_at?->toIso8601ZuluString(),
            'state_at' => $h->state_at->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    private static function fields(array $item): array
    {
        return [
            'company_code' => self::code($item['company_code']), 'name' => mb_substr((string) $item['name'], 0, 120),
            'town' => isset($item['town']) ? mb_substr((string) $item['town'], 0, 120) : null, 'kind' => in_array($item['kind'] ?? null, Hub::KINDS, true) ? $item['kind'] : 'local', 'address' => $item['address'] ?? null,
            'msa_reference' => $item['msa_reference'] ?? null, 'note' => $item['note'] ?? null,
            'status' => ($item['status'] ?? 'active') === 'removed' ? 'removed' : 'active', 'console' => $item['console'] ?? null,
            'created_by' => $item['created_by'] ?? null, 'changed_by' => $item['changed_by'] ?? null, 'removed_by' => $item['removed_by'] ?? null,
            'removed_reason' => $item['removed_reason'] ?? null, 'removed_at' => $item['removed_at'] ?? null,
            'state_at' => Carbon::parse($item['state_at']),
        ];
    }

    /** What a console reads. */
    public static function data(Hub $h): array
    {
        $s = self::state($h);
        $s['hub_id'] = $s['uid'];
        unset($s['uid'], $s['state_at']);
        $s['updated_at'] = $h->updated_at?->toIso8601ZuluString();

        return $s;
    }

    /** What NexusLMS and the instructor DMZ need of a hub. */
    public static function brief(Hub $h): array
    {
        return ['hub_id' => $h->uid, 'company_code' => $h->company_code, 'name' => $h->name, 'town' => $h->town, 'kind' => $h->kind, 'address' => $h->address, 'status' => $h->status];
    }

    /**
     * For NexusLMS (GET /v1/practical/hubs): every active list by code, and
     * RETAIL. The hash lets NexusLMS skip an unchanged answer.
     *
     * @return array{hash: string, lists: array<string, list<array>>, retail: list<array>}
     */
    public static function lists(): array
    {
        $lists = [];
        foreach (Hub::where('status', 'active')->orderBy('company_code')->orderBy('name')->get() as $h) {
            $lists[$h->company_code][] = array_diff_key(self::brief($h), ['company_code' => 1, 'status' => 1]);
        }
        $retail = $lists[Hub::RETAIL] ?? [];
        unset($lists[Hub::RETAIL]);

        return ['hash' => hash('sha256', json_encode([$lists, $retail])), 'lists' => (object) $lists, 'retail' => $retail];
    }
}
