<?php

namespace App\Services\Enroll;

use App\Models\Catalog;
use App\Models\CompanyCode;
use App\Models\EnrollmentRequest;
use App\Models\Group;
use App\Models\Platform;
use App\Models\PlatformKey;
use App\Models\School;
use App\Models\Setting;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * On a satellite: takes an enrollment from a platform (round 3 stage 2,
 * decisions 53, 61, 63-67; nexusdmz docs/api/enrollments.md format 1).
 *
 * Each line is checked at once against the platform key's schools and the
 * school's catalog: school allowed and known, course or package published,
 * company known, required fields present, values in their format. Lines
 * that fail are refused with a code; the others are accepted and wait for
 * the Sun's next push to collect them. Sensitive values are encrypted and
 * kept only until then (decision 64). The answer is a receipt; the same
 * idempotency key with the same body answers the same receipt.
 */
class EnrollmentIntake
{
    public const TYPES = ['course', 'curriculum', 'bundle', 'extension', 'group_seats'];

    public const CYCLES = 'cycles';

    public function __construct(private Catalogs $catalogs, private Invitations $invitations) {}

    /** @return array{0: int, 1: array} HTTP status and body */
    public function accept(PlatformKey $key, array $body): array
    {
        $platform = $key->platform;
        $hash = hash('sha256', json_encode(self::canonical($body)));
        $existing = EnrollmentRequest::where('platform_id', $platform->id)->where('idempotency_key', $body['idempotency_key'])->first();
        if ($existing) {
            return $existing->body_hash === $hash
                ? [202, $this->receipt($existing)]
                : [409, ['error' => 'idempotency_conflict', 'message' => 'This idempotency key was used before with a different body.']];
        }

        // Round 5: an order made from an invitation (decision 101).
        $invitation = null;
        if (filled($body['invitation_id'] ?? null)) {
            [$invitation, $error] = $this->invitations->forOrder($platform, (string) $body['invitation_id']);
            if ($error) {
                return [422, $error];
            }
        }

        $allowed = $platform->school_uids ?? [];
        $schools = School::whereIn('uid', collect($body['line_items'])->pluck('school_id')->unique())->get()->keyBy('uid');
        $catalogs = Catalog::whereIn('school_id', $schools->pluck('id'))->get()->keyBy('school_id');
        $lines = [];
        $sensitive = [];
        $results = [];
        foreach (array_values($body['line_items']) as $i => $item) {
            // The order's EAN is every line's unless a line names its own; none = RETAIL (user, 2026-12-10).
            if (! filled($item['ean'] ?? null) && filled($body['ean'] ?? null)) {
                $item['ean'] = $body['ean'];
            }
            $school = $schools->get($item['school_id']);
            $catalog = $school ? $catalogs->get($school->id) : null;
            if ($invitation) {
                $item['company_id'] = $invitation->company_id; // the invitation's company
                // Its group and seat, when the invitation names them (round 6, decisions 88, 108).
                $invited = Invitations::lineFor($invitation, $item);
                foreach (['lms_group_id', 'seat_id'] as $k) {
                    if (empty($item[$k]) && ! empty($invited[$k])) {
                        $item[$k] = $invited[$k];
                    }
                }
            }
            // On onboarding orders the order_id is the EAN, whatever the line's company (round 8, decision 115,
            // user 2026-12-11; the onboarding tools answer for their order IDs). A walk-in's or the store's
            // order number is never an EAN (user, 2026-12-11).
            if (! filled($item['ean'] ?? null) && ($body['source'] ?? null) === 'onboarding') {
                $orderId = trim((string) $body['order_id']);
                if (strlen($orderId) <= 32 && preg_match('/^[A-Za-z0-9._-]+$/', $orderId)) {
                    $item['ean'] = $orderId;
                }
            }
            // Routing (AEA-REF-ROUTE-001, user 2026-12-13): a course named by its code and language.
            $routed = $this->route($item, $school, $catalog, $platform);
            if (isset($routed['refusal'])) {
                $lines[] = ['index' => $i] + array_intersect_key($item, array_flip(['school_id', 'type', 'course_code', 'language', 'email']));
                $results[] = ['index' => $i, 'status' => 'refused'] + $routed['refusal'];

                continue;
            }
            $item = $routed['item'];
            [$line, $secret, $refusal] = $this->line($i, $item, in_array($item['school_id'], $allowed, true), $school, $catalog);
            if ($invitation && ! $refusal && ($problem = Invitations::lineProblem($invitation, $item))) {
                [$secret, $refusal] = [[], $problem];
            }
            $lines[] = $line;
            if ($secret !== []) {
                $sensitive[$i] = $secret;
            }
            $results[] = ['index' => $i, 'status' => $refusal ? 'refused' : 'accepted'] + ($refusal ?? []);
        }

        // The order's rules (the bundled MMPI-3 only with Level III or a renewal; the retail one never with them).
        foreach ($this->orderRules($lines, $results, $catalogs, $schools) as $i => $refusal) {
            $results[$i] = ['index' => $i, 'status' => 'refused'] + $refusal;
            unset($sensitive[$i]);
        }

        $refused = collect($results)->where('status', 'refused');
        if ($refused->count() === count($results) && $refused->every(fn ($r) => $r['code'] === 'school_not_allowed')) {
            return [403, ['error' => 'school_not_allowed', 'message' => 'Your key may not enroll into the schools named.']];
        }

        $request = DB::transaction(fn () => EnrollmentRequest::create([
            'receipt' => 'enr_'.Str::lower((string) Str::ulid()),
            'platform_id' => $platform->id,
            'idempotency_key' => $body['idempotency_key'],
            'body_hash' => $hash,
            'order_id' => $body['order_id'],
            'source' => $body['source'] ?? null,
            'purchaser' => $body['purchaser'] ?? null,
            'status' => $refused->count() === count($results) ? 'refused' : 'received',
            'lines' => $lines,
            'sensitive' => $sensitive === [] ? null : Crypt::encryptString(json_encode($sensitive)),
            'results' => $results,
            'invitation_uid' => $invitation?->uid,
        ]));
        if ($invitation) {
            $this->invitations->submitted($invitation, $request->receipt, $request->status);
        }

        return [202, $this->receipt($request)];
    }

    /**
     * A line naming its course by routing code (and language) gets the
     * course's id from the school's catalog. A code that belongs to another
     * school this platform may enroll into is refused with that school's ID
     * (wrong_school), so a student never lands in the wrong school.
     *
     * @return array{item?: array, refusal?: array}
     */
    private function route(array $item, ?School $school, ?Catalog $catalog, Platform $platform): array
    {
        $code = isset($item['course_code']) && is_string($item['course_code']) ? strtoupper(trim($item['course_code'])) : '';
        $type = $item['type'] ?? null;
        if ($code === '') {
            if (! isset($item['course_id']) && $type !== 'extension') {
                return ['refusal' => ['code' => 'invalid', 'message' => 'Name the course by course_id, or by course_code (and language).']];
            }

            return ['item' => $item];
        }
        if (in_array($type, ['curriculum', 'bundle', 'extension'], true)) {
            return ['item' => $item]; // packages and extensions are named by id
        }
        $language = isset($item['language']) ? strtolower((string) $item['language']) : null;
        $find = fn (?Catalog $c) => $c ? self::byCode((array) ($c->data['courses'] ?? []), $code, $language) : null;
        if ($catalog && ($course = $find($catalog))) {
            if (isset($item['course_id']) && (int) $item['course_id'] !== (int) $course['id']) {
                return ['refusal' => ['code' => 'code_mismatch', 'message' => "course_id {$item['course_id']} is not {$code} at this school.", 'course_id' => (int) $course['id']]];
            }

            return ['item' => ['course_id' => (int) $course['id']] + $item];
        }
        if ($catalog && in_array($code, array_map('strtoupper', (array) ($catalog->data['unpublished_course_codes'] ?? [])), true)) {
            return ['refusal' => ['code' => 'course_not_published', 'message' => "{$code} is not published at this school."]];
        }
        // Not at this school: is it at another school this platform enrolls into?
        foreach (Catalog::with('school')->whereIn('school_id', $platform->schoolIds())->get() as $other) {
            if ($other->school_id !== $school?->id && ($course = $find($other))) {
                return ['refusal' => ['code' => 'wrong_school', 'message' => "{$code} is taught at {$other->school->name}, not at this school.",
                    'school_id' => $other->school->uid, 'course_id' => (int) $course['id']]];
            }
        }

        return ['refusal' => ['code' => 'unknown_course', 'message' => $language ? "No course {$code} in that language at this school." : "No course {$code} at this school."]];
    }

    /** A catalog course by code and language: the code as written, or the code with -EN / -ES. */
    public static function byCode(array $courses, string $code, ?string $language): ?array
    {
        $codes = $language ? [$code, $code.'-'.strtoupper($language)] : [$code];
        foreach ($codes as $c) {
            $hits = array_values(array_filter($courses, fn ($course) => strtoupper((string) ($course['code'] ?? '')) === $c
                && ($language === null || ($course['language'] ?? 'en') === $language)));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /**
     * The catalog's order rules over the accepted lines (2026-12-13): a
     * course with requires_any needs one of those codes in the same order;
     * one with excludes_any may not share the order with any of them.
     *
     * @return array<int, array> refusals by line index
     */
    private function orderRules(array $lines, array $results, $catalogs, $schools): array
    {
        $courseOf = function (array $line) use ($catalogs, $schools): ?array {
            $school = $schools->get($line['school_id'] ?? '');
            $catalog = $school ? $catalogs->get($school->id) : null;
            if (! $catalog || ! isset($line['course_id']) || ! in_array($line['type'] ?? null, ['course', 'group_seats'], true)) {
                return null;
            }

            return collect($catalog->data['courses'] ?? [])->firstWhere('id', (int) $line['course_id']);
        };
        $accepted = [];
        foreach ($lines as $i => $line) {
            if (($results[$i]['status'] ?? null) === 'accepted' && ($course = $courseOf($line))) {
                $accepted[$i] = $course;
            }
        }
        $codes = array_values(array_filter(array_map(fn ($c) => isset($c['code']) ? strtoupper((string) $c['code']) : null, $accepted)));
        $refusals = [];
        foreach ($accepted as $i => $course) {
            $others = array_values(array_diff($codes, [strtoupper((string) ($course['code'] ?? ''))]));
            $needs = array_map('strtoupper', (array) ($course['requires_any'] ?? []));
            $never = array_map('strtoupper', (array) ($course['excludes_any'] ?? []));
            $name = $course['code'] ?? $course['title'] ?? 'This course';
            if ($needs !== [] && array_intersect($needs, $others) === []) {
                $refusals[$i] = ['code' => 'requires_course', 'message' => "{$name} is only ordered with one of: ".implode(', ', $needs).'.', 'requires_any' => $needs];
            } elseif ($never !== [] && ($clash = array_values(array_intersect($never, $others))) !== []) {
                $refusals[$i] = ['code' => 'not_with', 'message' => "{$name} is never ordered with ".implode(', ', $clash).'.', 'excludes_any' => $never];
            }
        }

        return $refusals;
    }

    /** @return array{0: array, 1: array, 2: ?array} the line without sensitive values, its sensitive values, a refusal */
    private function line(int $i, array $item, bool $allowed, ?School $school, ?Catalog $catalog): array
    {
        $fields = collect($catalog?->data['fields'] ?? [])->keyBy('key');
        $profile = (array) ($item['profile'] ?? []);
        $secret = [];
        $plain = [];
        foreach ($profile as $k => $v) {
            if ($fields->get($k)['sensitive'] ?? false) {
                $secret[$k] = $v;
            } else {
                $plain[$k] = $v;
            }
        }
        $companyId = Catalogs::company($item['company_id'] ?? null);
        // Round 8 (decisions 116-117): a line with an EAN carries its company code, and naming no company
        // (or RETAIL) leaves it with none rather than RETAIL: the code designates the company at the Sun.
        $code = CompanyCode::fromEan($item['ean'] ?? null);
        if ($companyId === Catalogs::RETAIL && filled($item['ean'] ?? null) && ($item['type'] ?? null) !== 'group_seats') {
            $companyId = null;
        }
        $line = ['index' => $i, 'company_id' => $companyId, 'company_code' => $code, 'profile' => $plain, 'sensitive_keys' => array_keys($secret)]
            + array_intersect_key($item, array_flip(['school_id', 'type', 'course_id', 'quantity', 'extension_days', 'email', 'first_name', 'last_name', 'phone', 'state', 'amount', 'class_purchased', 'store_line_id', 'lms_group_id', 'seat_id', 'ean']));
        $refuse = fn (string $code, string $message, array $extra = []) => [$line, [], ['code' => $code, 'message' => $message] + $extra];

        if (! $allowed) {
            return $refuse('school_not_allowed', 'Your key may not enroll into this school.');
        }
        if (! $school || ! $catalog) {
            return $refuse('unknown_school', 'This satellite has no catalog for that school.');
        }
        $type = $item['type'];
        $courseId = isset($item['course_id']) ? (int) $item['course_id'] : null;
        $data = $catalog->data;
        if ($type === 'curriculum' || $type === 'bundle') {
            if (! in_array($courseId, array_map('intval', array_column($data['packages'] ?? [], 'id')), true)) {
                return in_array($courseId, array_map('intval', $data['unpublished_package_ids'] ?? []), true)
                    ? $refuse('course_not_published', 'That package is not published.')
                    : $refuse('unknown_course', 'No such package at this school.');
            }
        } elseif ($type !== 'extension' || $courseId !== null) {
            if (! in_array($courseId, array_map('intval', array_column($data['courses'] ?? [], 'id')), true)) {
                return in_array($courseId, array_map('intval', $data['unpublished_course_ids'] ?? []), true)
                    ? $refuse('course_not_published', 'That course is not published.')
                    : $refuse('unknown_course', 'No such course at this school.');
            }
        }
        // Company IDs come from LEXaiNOVA (round 5, decisions 94-95); only
        // seats need a group in NexusLMS that carries the company ID.
        if ($type === 'group_seats' && ! in_array($companyId, $this->catalogs->companyIds($catalog), true)) {
            return $refuse('unknown_company', 'That company is not in the catalog.');
        }
        // Round 6: a named group must be one this DMZ knows at the school (decision 88).
        if (! empty($item['lms_group_id']) && ! Group::where('school_id', $school->id)->where('lms_group_id', (int) $item['lms_group_id'])->where('status', '!=', 'removed')->exists()) {
            return $refuse('unknown_group', 'No such group at this school.');
        }
        if (! empty($item['seat_id']) && empty($item['lms_group_id'])) {
            return $refuse('group_required', 'A seat is named with its group (lms_group_id).');
        }
        foreach ($profile as $k => $v) {
            $field = $fields->get($k);
            if (! $field) {
                return $refuse('invalid_value', 'This school has no such field.', ['key' => (string) $k]);
            }
            if (! FieldRules::empty($v) && ($why = FieldRules::problem($field, $v))) {
                return $refuse('invalid_value', $why, ['key' => (string) $k]);
            }
        }
        if (in_array($type, ['course', 'curriculum', 'bundle'], true)) {
            foreach ($fields as $k => $field) {
                if (! empty($field['required']) && FieldRules::empty($profile[$k] ?? null)) {
                    return $refuse('missing_field', ($field['label'] ?? $k).' is required.', ['key' => (string) $k]);
                }
            }
        }

        return [$line, $secret, null];
    }

    public function receipt(EnrollmentRequest $r): array
    {
        return [
            'receipt' => $r->receipt,
            'idempotency_key' => $r->idempotency_key,
            'status' => $r->status,
            'check_again_after' => $this->checkAgainAfter($r),
            'lines' => array_map(fn ($l) => array_intersect_key($l, array_flip(['index', 'status', 'code', 'message', 'key'])), $r->results),
        ];
    }

    /** GET /v1/enroll/orders/{key} */
    public function lookup(EnrollmentRequest $r): array
    {
        return [
            'receipt' => $r->receipt,
            'idempotency_key' => $r->idempotency_key,
            'status' => $r->status,
            'check_again_after' => $this->checkAgainAfter($r),
            'received_at' => $r->created_at->toIso8601ZuluString(),
            'collected_at' => $r->collected_at?->toIso8601ZuluString(),
            'completed_at' => $r->completed_at?->toIso8601ZuluString(),
            'lines' => $r->results,
        ];
    }

    /**
     * When to look again (decision 78), from the cycles the Sun last told
     * this satellite: waiting for the Sun's push, then the school's cycle,
     * then the push that brings the result back. Null once finished.
     */
    public function checkAgainAfter(EnrollmentRequest $r): ?int
    {
        if ($r->finished()) {
            return null;
        }
        $cycles = (array) Setting::get(self::CYCLES, []);
        $push = (int) ($cycles['push_seconds'] ?? 60);
        if ($r->status !== 'collected') {
            return max(15, $push);
        }
        $uids = collect($r->lines)->pluck('school_id')->unique();
        $school = $uids->map(fn ($u) => (int) ($cycles['schools'][$u] ?? 60))->max() ?? 60;

        return max(15, $school);
    }

    private static function canonical(mixed $v): mixed
    {
        if (! is_array($v)) {
            return $v;
        }
        if (array_is_list($v)) {
            return array_map([self::class, 'canonical'], $v);
        }
        ksort($v);

        return array_map([self::class, 'canonical'], $v);
    }
}
