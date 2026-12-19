<?php

namespace App\Services\Enroll;

use App\Models\AuditEntry;
use App\Models\Catalog;
use App\Models\Console;
use App\Models\Group;
use App\Models\InboundRequest;
use App\Models\Invitation;
use App\Models\Person;
use App\Models\Platform;
use App\Models\Satellite;
use App\Models\School;
use App\Models\Seat;
use App\Support\Normalize;
use App\Support\Seq;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Invitations (round 5, intent/32 decisions 97-103).
 *
 * A LEXaiNOVA console writes an invitation to a satellite when it emails a
 * student about an enrollment: its ID (the EAN, decision 98), the company,
 * the student's name and email, the courses, and any values from the
 * schools' student dashboard fields (decision 97). It waits there for the
 * student's onboarding. The onboarding site checks it (ID, email and last
 * name), then sends the order with the invitation ID; the order goes up
 * through the Sun to NexusLMS as any enrollment does (decision 101).
 *
 * Every change at a satellite is marked for hand-up; the Sun keeps every
 * invitation (decision 99) and pushes it to each satellite carrying its
 * schools, so it can be redeemed through another satellite too. The newest
 * state wins (state_at). LEXaiNOVA is the final authority: a console may
 * revoke an invitation or set how long it lives (decision 102).
 */
class Invitations
{
    /** Invitation lines name courses or packages, never seats or extensions. */
    public const TYPES = ['course', 'curriculum', 'bundle'];

    /** This DMZ's name, for the record of where an invitation was written. */
    public static function here(): string
    {
        return (string) (parse_url((string) config('app.url'), PHP_URL_HOST) ?: config('app.name'));
    }

    /**
     * POST /v1/console/invitations. Checked against the catalogs this
     * satellite holds. The same ID with the same content answers the same
     * invitation; with different content it is refused.
     *
     * @return array{0: int, 1: array}
     */
    public function create(Console $console, string $user, array $body, callable $allows): array
    {
        $uid = $body['invitation_id'];
        $company = Catalogs::company($body['company_id'] ?? null);
        $email = Normalize::email($body['email']);
        $lines = [];
        $errors = [];
        $schools = School::whereIn('uid', collect($body['lines'])->pluck('school_id')->unique())->get()->keyBy('uid');
        $catalogs = Catalog::whereIn('school_id', $schools->pluck('id'))->get()->keyBy('school_id');
        $fields = collect();
        foreach (array_values($body['lines']) as $i => $l) {
            $school = $schools->get($l['school_id']);
            $catalog = $school ? $catalogs->get($school->id) : null;
            if (! $school || ! $catalog) {
                $errors["lines.{$i}"] = ['unknown_school', 'This satellite has no catalog for that school.'];

                continue;
            }
            foreach ($catalog->data['fields'] ?? [] as $f) {
                $fields[$f['key']] ??= $f;
            }
            if (! $allows($school->id, Catalogs::isRetail($company) ? null : $company)) {
                $errors["lines.{$i}"] = ['out_of_scope', 'That school or company is outside this console\'s scope.'];

                continue;
            }
            $id = (int) $l['course_id'];
            $list = $l['type'] === 'course' ? 'courses' : 'packages';
            $unpublished = $l['type'] === 'course' ? 'unpublished_course_ids' : 'unpublished_package_ids';
            if (! in_array($id, array_map('intval', array_column($catalog->data[$list] ?? [], 'id')), true)) {
                $errors["lines.{$i}"] = in_array($id, array_map('intval', $catalog->data[$unpublished] ?? []), true)
                    ? ['course_not_published', 'That course or package is not published.']
                    : ['unknown_course', 'No such course or package at this school.'];

                continue;
            }
            // Round 6 (decisions 88, 108): the line may name the group whose seat it takes, and the seat.
            $line = ['school_id' => $school->uid, 'type' => $l['type'], 'course_id' => $id];
            if (! empty($l['lms_group_id'])) {
                $group = Group::where('school_id', $school->id)->where('lms_group_id', (int) $l['lms_group_id'])->where('status', '!=', 'removed')->first();
                if (! $group || ! $allows($school->id, $group->company_id)) {
                    $errors["lines.{$i}"] = ['unknown_group', 'No such group at this school in this console\'s scope.'];

                    continue;
                }
                $line['lms_group_id'] = (int) $group->lms_group_id;
                if (! empty($l['seat_id'])) {
                    $seat = Seat::where('uid', $l['seat_id'])->first();
                    if (! $seat || (int) $seat->lms_group_id !== $line['lms_group_id'] || $seat->school_id !== $school->id || ($l['type'] === 'course' && (int) $seat->lms_course_id !== $id) || $seat->status !== 'available') {
                        $errors["lines.{$i}"] = ['seat_not_available', 'That seat is not an unused seat of this group and course.'];

                        continue;
                    }
                    $line['seat_id'] = $seat->uid;
                }
            } elseif (! empty($l['seat_id'])) {
                $errors["lines.{$i}"] = ['group_required', 'A seat is named with its group (lms_group_id).'];

                continue;
            }
            $lines[] = $line;
        }
        $values = [];
        foreach ((array) ($body['values'] ?? []) as $key => $value) {
            $field = $fields->get($key);
            // Kept in the field's own spelling ("SR" → "Sr", "Texas" → "TX"; user, 2026-12-19).
            [$clean, $problem] = $field && ! FieldRules::empty($value) ? FieldRules::normalize($field, $value) : [$value, null];
            $why = match (true) {
                ! $field => 'None of the invited schools has this field.',
                ! empty($field['sensitive']) => 'Sensitive values are never written to an invitation; the student gives them at onboarding.',
                ! empty($field['acknowledgement']) => 'Only the student can confirm a statement, at onboarding.',
                default => $problem,
            };
            if ($why) {
                $errors["values.{$key}"] = ['invalid_value', $why];
            }
            $values[$key] = $clean;
        }
        if ($errors !== []) {
            return [422, ['error' => 'invalid', 'errors' => array_map(fn ($e) => ['code' => $e[0], 'message' => $e[1]], $errors)]];
        }

        $content = [
            'company_id' => $company, 'email' => $email,
            'first_name' => $body['first_name'] ?? null, 'last_name' => $body['last_name'] ?? null,
            'lines' => $lines, 'values' => (object) $values, 'parts' => (object) ($body['parts'] ?? []),
            'expires_at' => isset($body['expires_at']) ? Carbon::parse($body['expires_at'])->utc()->toIso8601ZuluString() : null,
        ];
        $existing = Invitation::where('uid', $uid)->first();
        if ($existing) {
            return $this->content($existing) == $content
                ? [200, self::data($existing)]
                : [409, ['error' => 'invitation_exists', 'message' => 'This invitation ID was used before with different content.']];
        }
        $inv = Invitation::create([
            'uid' => $uid, 'console' => $console->name, 'origin' => self::here(),
            'company_id' => $company, 'email' => $email,
            'first_name' => $content['first_name'], 'last_name' => $content['last_name'],
            'lines' => $lines, 'school_uids' => array_values(array_unique(array_column($lines, 'school_id'))),
            'values' => (array) $content['values'], 'parts' => (array) $content['parts'], 'expires_at' => $content['expires_at'],
            'status' => 'waiting', 'created_by' => $user, 'state_at' => now(), 'pending_handup' => true,
        ]);
        AuditEntry::record('invitation_written', "invitation {$uid}", ['company_id' => $company, 'lines' => $lines], "console {$console->name} for {$user}");

        return [201, self::data($inv)];
    }

    /** What a repeat of the same invitation must match. */
    private function content(Invitation $i): array
    {
        return [
            'company_id' => $i->company_id, 'email' => $i->email, 'first_name' => $i->first_name, 'last_name' => $i->last_name,
            'lines' => $i->lines, 'values' => (object) ($i->values ?? []), 'parts' => (object) ($i->parts ?? []),
            'expires_at' => $i->expires_at?->utc()->toIso8601ZuluString(),
        ];
    }

    /** POST /v1/console/invitations/{id}/revoke (decision 102). */
    public function revoke(Invitation $inv, string $user, string $reason, Console $console): Invitation
    {
        if (! in_array($inv->status, ['revoked', 'enrolled', 'partial', 'refused'], true)) {
            $inv->update([
                'status' => 'revoked', 'revoked_at' => now(), 'revoked_by' => $user, 'revoke_reason' => $reason,
                'state_at' => now(), 'pending_handup' => true,
            ]);
            AuditEntry::record('invitation_revoked', "invitation {$inv->uid}", ['reason' => $reason], "console {$console->name} for {$user}");
        }

        return $inv;
    }

    /** PATCH /v1/console/invitations/{id}: how long it lives (null = until revoked). */
    public function expire(Invitation $inv, ?string $expiresAt, string $user, Console $console): Invitation
    {
        $inv->update(['expires_at' => $expiresAt ? Carbon::parse($expiresAt) : null, 'state_at' => now(), 'pending_handup' => true]);
        AuditEntry::record('invitation_lifetime', "invitation {$inv->uid}", ['expires_at' => $inv->expires_at?->toIso8601ZuluString()], "console {$console->name} for {$user}");

        return $inv;
    }

    /**
     * POST /v1/enroll/invitations/verify: the onboarding site proves the
     * student holds the invitation (its ID, the invited email and the last
     * name). A wrong email or name counts a failed check; after
     * MAX_CHECKS the invitation locks until the console writes a new one.
     * The answer never says which part was wrong.
     *
     * @return array{0: int, 1: array}
     */
    public function verify(Platform $platform, string $uid, string $email, string $lastName): array
    {
        return DB::transaction(function () use ($platform, $uid, $email, $lastName) {
            $inv = Invitation::where('uid', $uid)->lockForUpdate()->first();
            if (! $inv) {
                return [404, ['error' => 'not_found']];
            }
            if (array_diff($inv->school_uids, $platform->school_uids ?? []) !== []) {
                return [403, ['error' => 'school_not_allowed', 'message' => 'Your key may not enroll into every school this invitation names.']];
            }
            $status = $inv->currentStatus();
            if ($status === 'locked') {
                return [423, ['error' => 'locked', 'message' => 'Too many failed checks. Ask for a new invitation.']];
            }
            if (in_array($status, ['revoked', 'expired'], true)) {
                return [410, ['error' => $status]];
            }
            $matches = Normalize::email($email) === $inv->email
                && Normalize::name($lastName) === Normalize::name((string) $inv->last_name);
            if (! $matches) {
                $inv->failed_checks++;
                if ($inv->failed_checks >= Invitation::MAX_CHECKS) {
                    $inv->locked_at = now();
                }
                $inv->fill(['state_at' => now(), 'pending_handup' => true])->save();

                return [404, ['error' => 'not_found']];
            }
            // Decision 100: who the student is, from what this satellite holds (the Sun's people included).
            $known = Person::whereHas('contacts', fn ($q) => $q->where('kind', 'email')->where('value', $inv->email))->value('dmz_id');
            $inv->fill([
                'status' => $inv->status === 'waiting' ? 'opened' : $inv->status,
                'opened_at' => $inv->opened_at ?? now(),
                'dmz_id' => $known ?? $inv->dmz_id,
                'state_at' => now(), 'pending_handup' => true,
            ])->save();

            return [200, self::data($inv, forPlatform: true) + ['student' => ['returning' => $known !== null]]];
        });
    }

    /**
     * An order naming an invitation: the invitation must still be usable,
     * and each line must be one it names, for its email. Lines take the
     * invitation's company.
     *
     * @return array{0: ?Invitation, 1: ?array} the invitation, or an error body
     */
    public function forOrder(Platform $platform, string $uid): array
    {
        $inv = Invitation::where('uid', $uid)->first();
        if (! $inv || array_diff($inv->school_uids, $platform->school_uids ?? []) !== []) {
            return [null, ['error' => 'unknown_invitation', 'message' => 'No such invitation for your key.']];
        }
        if (! $inv->usable()) {
            return [null, ['error' => 'invitation_not_usable', 'status' => $inv->currentStatus(), 'message' => 'This invitation can no longer be used.']];
        }

        return [$inv, null];
    }

    /** Why an order line doesn't fit its invitation, or null. */
    /** The invitation's line an order line matches (school, type, course), if any. */
    public static function lineFor(Invitation $inv, array $item): ?array
    {
        foreach ($inv->lines as $l) {
            if ($l['school_id'] === ($item['school_id'] ?? null) && $l['type'] === ($item['type'] ?? null) && (int) $l['course_id'] === (int) ($item['course_id'] ?? 0)) {
                return $l;
            }
        }

        return null;
    }

    public static function lineProblem(Invitation $inv, array $item): ?array
    {
        if (Normalize::email((string) ($item['email'] ?? '')) !== $inv->email) {
            return ['code' => 'not_invited', 'message' => 'This line is for a different email than the invitation.'];
        }
        foreach ($inv->lines as $l) {
            if ($l['school_id'] === ($item['school_id'] ?? null) && $l['type'] === ($item['type'] ?? null) && (int) $l['course_id'] === (int) ($item['course_id'] ?? 0)) {
                return null;
            }
        }

        return ['code' => 'not_invited', 'message' => 'The invitation does not name this course.'];
    }

    public function submitted(Invitation $inv, string $receipt, string $status): void
    {
        $inv->update([
            'status' => $status === 'refused' ? 'refused' : 'submitted',
            'receipt' => $receipt, 'state_at' => now(), 'pending_handup' => true,
        ]);
    }

    /** The invitation's status once its order has a result. */
    public static function fromOrderStatus(string $status): ?string
    {
        return match ($status) {
            'completed' => 'enrolled',
            'partial' => 'partial',
            'refused' => 'refused',
            default => null,
        };
    }

    /** On a satellite: the Sun's update on an order also settles its invitation. */
    public static function orderUpdated(?string $uid, string $status): void
    {
        $next = self::fromOrderStatus($status);
        if (! $uid || ! $next) {
            return;
        }
        Invitation::where('uid', $uid)->whereNotIn('status', ['revoked', $next])->update(['status' => $next]);
    }

    /** On the Sun: an order's result settles its invitation, and every satellite hears. */
    public static function inboundUpdated(InboundRequest $inbound, string $status): void
    {
        $next = self::fromOrderStatus($status);
        if (! $inbound->invitation_uid || ! $next) {
            return;
        }
        $inv = Invitation::where('uid', $inbound->invitation_uid)->first();
        if ($inv && ! in_array($inv->status, ['revoked', $next], true)) {
            $inv->update(['status' => $next, 'state_at' => now(), 'seq' => Seq::next()]);
        }
    }

    /** What a satellite hands up: invitations changed here and not yet seen back from the Sun. */
    public static function handup(): array
    {
        return Invitation::where('pending_handup', true)->orderBy('id')->limit(500)->get()->map(fn ($i) => self::state($i))->all();
    }

    /** On the Sun: invitations a satellite handed up. The newest state wins; the Sun always tells the satellites again. */
    public function fromSatellite(Satellite $satellite, array $items): void
    {
        foreach ($items as $item) {
            DB::transaction(function () use ($satellite, $item) {
                $inv = Invitation::where('uid', $item['uid'])->lockForUpdate()->first();
                $at = Carbon::parse($item['state_at']);
                if ($inv && $inv->state_at->gt($at)) {
                    $inv->update(['seq' => Seq::next()]); // ours is newer: send it back down

                    return;
                }
                $inv ??= new Invitation(['uid' => $item['uid']]);
                $inv->fill(self::fields($item) + ['origin' => $item['origin'] ?? $satellite->name, 'pending_handup' => false, 'seq' => Seq::next()])->save();
            });
        }
    }

    /** On a satellite: an invitation as the Sun holds it. */
    public function fromSun(array $item): void
    {
        $inv = Invitation::where('uid', $item['uid'])->lockForUpdate()->first();
        $at = Carbon::parse($item['state_at']);
        if ($inv && $inv->state_at->gt($at)) {
            return; // changed here since: our hand-up brings it to the Sun
        }
        $inv ??= new Invitation(['uid' => $item['uid']]);
        $inv->fill(self::fields($item) + ['origin' => $item['origin'] ?? null, 'pending_handup' => false])->save();
    }

    /** An invitation's whole state, as it travels between DMZs. */
    public static function state(Invitation $i): array
    {
        return [
            'uid' => $i->uid, 'console' => $i->console, 'origin' => $i->origin, 'company_id' => $i->company_id,
            'email' => $i->email, 'first_name' => $i->first_name, 'last_name' => $i->last_name,
            'lines' => $i->lines, 'values' => (object) ($i->values ?? []), 'parts' => (object) ($i->parts ?? []), 'status' => $i->status,
            'expires_at' => $i->expires_at?->toIso8601ZuluString(), 'opened_at' => $i->opened_at?->toIso8601ZuluString(),
            'failed_checks' => (int) $i->failed_checks, 'locked_at' => $i->locked_at?->toIso8601ZuluString(),
            'revoked_at' => $i->revoked_at?->toIso8601ZuluString(), 'revoked_by' => $i->revoked_by, 'revoke_reason' => $i->revoke_reason,
            'receipt' => $i->receipt, 'dmz_id' => $i->dmz_id, 'created_by' => $i->created_by,
            'created_at' => $i->created_at?->toIso8601ZuluString(), 'state_at' => $i->state_at->format('Y-m-d\TH:i:s.uP'),
        ];
    }

    private static function fields(array $item): array
    {
        $lines = (array) $item['lines'];

        return [
            'console' => $item['console'] ?? null, 'company_id' => $item['company_id'], 'email' => $item['email'],
            'first_name' => $item['first_name'] ?? null, 'last_name' => $item['last_name'] ?? null,
            'lines' => $lines, 'school_uids' => array_values(array_unique(array_column($lines, 'school_id'))),
            'values' => (array) ($item['values'] ?? []), 'parts' => (array) ($item['parts'] ?? []), 'status' => $item['status'],
            'expires_at' => $item['expires_at'] ?? null, 'opened_at' => $item['opened_at'] ?? null,
            'failed_checks' => (int) ($item['failed_checks'] ?? 0), 'locked_at' => $item['locked_at'] ?? null,
            'revoked_at' => $item['revoked_at'] ?? null, 'revoked_by' => $item['revoked_by'] ?? null,
            'revoke_reason' => $item['revoke_reason'] ?? null, 'receipt' => $item['receipt'] ?? null,
            'dmz_id' => $item['dmz_id'] ?? null, 'created_by' => $item['created_by'] ?? null,
            'state_at' => Carbon::parse($item['state_at']),
        ];
    }

    /** An invitation as a console (or, with less, the onboarding site) reads it. */
    public static function data(Invitation $i, bool $forPlatform = false): array
    {
        $base = [
            'invitation_id' => $i->uid, 'status' => $i->currentStatus(), 'company_id' => $i->company_id,
            'email' => $i->email, 'first_name' => $i->first_name, 'last_name' => $i->last_name,
            'lines' => $i->lines, 'values' => (object) ($i->values ?? []), 'parts' => (object) ($i->parts ?? []),
            'expires_at' => $i->expires_at?->toIso8601ZuluString(),
        ];
        if ($forPlatform) {
            return $base;
        }

        return $base + [
            'console' => $i->console, 'written_at' => $i->origin, 'created_by' => $i->created_by,
            'created_at' => $i->created_at?->toIso8601ZuluString(), 'opened_at' => $i->opened_at?->toIso8601ZuluString(),
            'failed_checks' => (int) $i->failed_checks, 'locked_at' => $i->locked_at?->toIso8601ZuluString(),
            'revoked_at' => $i->revoked_at?->toIso8601ZuluString(), 'revoked_by' => $i->revoked_by, 'revoke_reason' => $i->revoke_reason,
            'receipt' => $i->receipt, 'dmz_student_id' => $i->dmz_id,
        ];
    }
}
