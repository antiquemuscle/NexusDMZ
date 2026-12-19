<?php

namespace App\Services\Enroll;

use App\Models\AuditEntry;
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
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/**
 * On a satellite: takes an enrollment from a platform (round 3 stage 2,
 * decisions 53, 61, 63-67; nexusdmz docs/api/enrollments.md format 1).
 *
 * Each line is checked at once against the platform key's schools and the
 * school's catalog: school allowed and known, course or package published,
 * company known, required fields present, values in their format. Values
 * are put in their field's form first where that can be worked out (best
 * guess, user 2026-12-19: case, state names, phones, SSNs, dates).
 *
 * Every line either goes on or waits for review (user, 2026-12-19): a line
 * with anything still wrong is held, with all its problems, for Command
 * Center to correct and resubmit (OrderReviews); the order's other lines go
 * on. Accepted lines wait for the Sun's next push to collect them.
 * Sensitive values are encrypted and kept only until then (decision 64), or
 * with a held line until its review closes; a wrong one is never kept. The
 * answer is a receipt; the same idempotency key with the same body answers
 * the same receipt.
 */
class EnrollmentIntake
{
    public const TYPES = ['course', 'curriculum', 'bundle', 'extension', 'group_seats'];

    public const CYCLES = 'cycles';

    /** The line's own fields, as kept and handed up. */
    public const LINE_KEYS = ['school_id', 'type', 'course_id', 'course_code', 'language', 'quantity', 'extension_days', 'email', 'first_name', 'last_name', 'phone', 'state', 'company_id', 'amount', 'class_purchased', 'store_line_id', 'lms_group_id', 'seat_id', 'ean'];

    public function __construct(private Catalogs $catalogs, private Invitations $invitations, private OrderReviews $reviews) {}

    /** @return array{0: int, 1: array} HTTP status and body */
    public function accept(PlatformKey $key, array $body): array
    {
        return $this->acceptFor($key->platform, $body);
    }

    /**
     * An order for a platform: from its key, or resubmitted from a review
     * by Command Center ($by, the console user; nothing is kept when a line
     * still has a problem: the console is answered 422 with them).
     *
     * @return array{0: int, 1: array}
     */
    public function acceptFor(Platform $platform, array $body, ?string $by = null, ?string $invitationUid = null): array
    {
        $hash = hash('sha256', json_encode(self::canonical($body)));
        $existing = EnrollmentRequest::where('platform_id', $platform->id)->where('idempotency_key', $body['idempotency_key'])->first();
        if ($existing) {
            return $existing->body_hash === $hash
                ? [202, $this->receipt($existing)]
                : [409, ['error' => 'idempotency_conflict', 'message' => 'This idempotency key was used before with a different body.']];
        }

        // Round 5: an order made from an invitation (decision 101). One that
        // can't be used holds its lines for review (user, 2026-12-19).
        $invitation = null;
        $invitationProblem = null;
        if (filled($body['invitation_id'] ?? null)) {
            [$invitation, $error] = $this->invitations->forOrder($platform, (string) $body['invitation_id']);
            if ($error) {
                $invitationProblem = ['code' => (string) ($error['error'] ?? 'invitation'), 'message' => (string) ($error['message'] ?? 'The invitation can not be used.'), 'key' => 'invitation_id'];
            }
        }
        $orderEan = is_scalar($body['ean'] ?? null) ? trim((string) $body['ean']) : null;

        $allowed = $platform->school_uids ?? [];
        $items = array_values(array_map(fn ($it) => is_array($it) ? $it : [], (array) $body['line_items']));
        $schools = School::whereIn('uid', collect($items)->pluck('school_id')->filter(fn ($u) => is_string($u))->map(fn ($u) => trim($u))->unique())->get()->keyBy('uid');
        $catalogs = Catalog::whereIn('school_id', $schools->pluck('id'))->get()->keyBy('school_id');
        $lines = [];
        $sensitive = [];
        $results = [];
        $held = []; // index => [problems, secret, sensitive keys, adjusted]
        foreach ($items as $i => $item) {
            [$item, $adjusted, $problems] = self::tidy($item);
            // The order's EAN is every line's unless a line names its own; none = RETAIL (user, 2026-12-10).
            if (! filled($item['ean'] ?? null) && filled($orderEan)) {
                $item['ean'] = $orderEan;
                if (strlen($orderEan) > 32 || ! preg_match('/^[A-Za-z0-9._-]+$/', $orderEan)) {
                    $problems[] = ['code' => 'invalid', 'message' => 'The EAN may have letters, digits, dots, dashes and underscores, at most 32.', 'key' => 'ean'];
                }
            }
            if ($invitationProblem) {
                $problems[] = $invitationProblem;
            }
            $school = $schools->get($item['school_id'] ?? '');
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
                $problems[] = $routed['refusal'];
            } else {
                $item = $routed['item'];
            }
            [$line, $secret, $lineProblems, $keys, $fixed] = $this->line($i, $item, in_array($item['school_id'] ?? null, $allowed, true), $school, $catalog, isset($routed['refusal']));
            $problems = array_merge($problems, $lineProblems);
            $adjusted = array_values(array_unique(array_merge($adjusted, $fixed)));
            if ($invitation && $problems === [] && ($problem = Invitations::lineProblem($invitation, $item))) {
                $problems[] = $problem;
            }
            $lines[] = $line;
            if ($problems !== []) {
                $held[$i] = [self::unique($problems), $secret, $keys, $adjusted];
                $results[] = ['index' => $i, 'status' => 'held'];

                continue;
            }
            if ($secret !== []) {
                $sensitive[$i] = $secret;
            }
            $results[] = ['index' => $i, 'status' => 'accepted'] + ($adjusted === [] ? [] : ['adjusted' => $adjusted]);
        }

        // The order's rules (the bundled MMPI-3 only with Level III or a renewal; the retail one never with them).
        foreach ($this->orderRules($lines, $results, $catalogs, $schools) as $i => $refusal) {
            $held[$i] = [[$refusal], $sensitive[$i] ?? [], array_fill_keys(array_keys($sensitive[$i] ?? []), 'on_file'), $results[$i]['adjusted'] ?? []];
            $results[$i] = ['index' => $i, 'status' => 'held'];
            unset($sensitive[$i]);
        }

        // A key that may enroll into none of the schools named is refused outright: nothing to review.
        if ($held !== [] && count($held) === count($results) && collect($held)->every(fn ($h) => collect($h[0])->every(fn ($p) => $p['code'] === 'school_not_allowed'))) {
            return [403, ['error' => 'school_not_allowed', 'message' => 'Your key may not enroll into the schools named.']];
        }
        // Command Center's resubmission is taken whole or not at all.
        if ($by !== null && $held !== []) {
            return [422, ['error' => 'invalid', 'message' => 'The line still has problems; nothing was sent.',
                'problems' => array_values(array_merge(...array_map(fn ($h) => $h[0], $held)))]];
        }

        $request = DB::transaction(function () use ($platform, $body, $hash, $lines, $sensitive, $results, $held, $invitation, $invitationUid) {
            foreach ($held as $i => [$problems]) {
                // The first problem's code and hints (a wrong school's ID and course), and every problem's message.
                $results[$i] += ['message' => 'Held for review: '.OrderReviews::summary($problems)] + $problems[0];
            }
            $request = EnrollmentRequest::create([
                'receipt' => 'enr_'.Str::lower((string) Str::ulid()),
                'platform_id' => $platform->id,
                'idempotency_key' => $body['idempotency_key'],
                'body_hash' => $hash,
                'order_id' => $body['order_id'],
                'source' => $body['source'] ?? null,
                'purchaser' => $body['purchaser'] ?? null,
                'status' => count($held) === count($results) ? 'held' : 'received',
                'lines' => $lines,
                'sensitive' => $sensitive === [] ? null : Crypt::encryptString(json_encode($sensitive)),
                'results' => $results,
                'invitation_uid' => $invitation?->uid ?? $invitationUid,
            ]);
            foreach ($held as $i => [$problems, $secret, $keys, $adjusted]) {
                $review = OrderReviews::open($request, $i, 'intake', $problems, array_diff_key($lines[$i], ['sensitive_keys' => 1]), $secret, $keys, $adjusted);
                $results[$i]['review'] = $review->uid;
                AuditEntry::record('order_review_opened', "review {$review->uid}", ['order_id' => $request->order_id, 'stage' => 'intake', 'codes' => array_column($problems, 'code')], $platform->name);
            }
            $request->update(['results' => $results]);
            $this->reviews->reconcile($request);

            return $request;
        });
        if ($invitation) {
            $this->invitations->submitted($invitation, $request->receipt, $request->status);
        }

        return [202, $this->receipt($request)];
    }

    /**
     * The line's own fields in their form (best guess, user 2026-12-19),
     * then checked as the order's format says. A field that can't be made
     * right is a problem, with its key; its value stays as sent.
     *
     * @return array{0: array, 1: list<string>, 2: list<array>} the line, keys reformatted, problems
     */
    public static function tidy(array $item): array
    {
        $adjusted = [];
        $set = function (string $k, mixed $v) use (&$item, &$adjusted) {
            if ($v !== $item[$k]) {
                $item[$k] = $v;
                $adjusted[] = $k;
            }
        };
        foreach (['school_id', 'course_code', 'first_name', 'last_name', 'company_id', 'ean', 'seat_id', 'store_line_id', 'class_purchased'] as $k) {
            if (isset($item[$k]) && is_string($item[$k])) {
                $set($k, trim(preg_replace('/\s+/u', ' ', $item[$k])));
            }
        }
        foreach (['type', 'language', 'email'] as $k) {
            if (isset($item[$k]) && is_string($item[$k])) {
                $set($k, mb_strtolower(trim($item[$k])));
            }
        }
        if (isset($item['language'])) {
            $set('language', ['english' => 'en', 'eng' => 'en', 'spanish' => 'es', 'español' => 'es', 'espanol' => 'es', 'spa' => 'es'][$item['language']] ?? $item['language']);
        }
        foreach (['course_id', 'quantity', 'extension_days', 'lms_group_id'] as $k) {
            if (isset($item[$k]) && is_string($item[$k]) && preg_match('/^\s*\d+\s*$/', $item[$k])) {
                $set($k, (int) trim($item[$k]));
            }
        }
        if (isset($item['phone']) && is_scalar($item['phone']) && ! FieldRules::empty($item['phone'])) {
            if (($p = FieldRules::phone($item['phone'])) !== null) {
                $set('phone', $p);
            }
        }
        if (isset($item['state']) && is_string($item['state']) && ($code = States::code($item['state'])) !== null) {
            $set('state', $code);
        }
        foreach ($item as $k => $v) {
            if ($v === '' && in_array($k, self::LINE_KEYS, true)) {
                $item[$k] = null; // an empty field is no value
            }
        }

        $v = Validator::make($item, [
            'school_id' => ['required', 'string', 'size:26'],
            'type' => ['required', 'in:'.implode(',', self::TYPES)],
            'course_id' => ['nullable', 'integer'],
            'course_code' => ['nullable', 'string', 'max:64'],
            'language' => ['nullable', 'in:en,es'],
            'quantity' => ['required_if:type,group_seats', 'nullable', 'integer', 'min:1', 'max:10000'],
            'extension_days' => ['nullable', 'integer', 'min:1'],
            'email' => ['required', 'email', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['nullable', 'string', 'max:255'],
            'phone' => ['nullable', 'string', 'max:50'],
            'state' => ['nullable', 'string', 'max:50'],
            'company_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'ean' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/'],
            'lms_group_id' => ['nullable', 'integer', 'min:1'],
            'seat_id' => ['nullable', 'string', 'regex:/^seat_[0-9a-z]{26}$/'],
            'profile' => ['nullable', 'array', 'max:100'],
        ]);
        $problems = [];
        foreach ($v->errors()->messages() as $key => $messages) {
            $problems[] = ['code' => 'invalid', 'message' => $messages[0], 'key' => $key];
        }
        if (isset($item['phone']) && ! FieldRules::empty($item['phone']) && FieldRules::phone($item['phone']) === null) {
            $problems[] = ['code' => 'invalid', 'message' => 'The phone must be a US number with its area code: (###)###-####.', 'key' => 'phone'];
        }
        if (isset($item['profile']) && ! is_array($item['profile'])) {
            $item['profile'] = [];
        }

        return [$item, $adjusted, $problems];
    }

    /** @param list<array> $problems  the same problem once */
    private static function unique(array $problems): array
    {
        return array_values(collect($problems)->unique(fn ($p) => ($p['code'] ?? '').'|'.($p['key'] ?? '').'|'.($p['message'] ?? ''))->all());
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

    /**
     * One line checked against its school. Every problem is collected (a
     * review shows them all at once), profile values put in their field's
     * form first. A sensitive value that is wrong is not kept ("reenter").
     *
     * @return array{0: array, 1: array, 2: list<array>, 3: array<string, string>, 4: list<string>}
     *                                                                                              the line without sensitive values, its good sensitive values, problems, sensitive keys (on_file|reenter), profile keys reformatted
     */
    private function line(int $i, array $item, bool $allowed, ?School $school, ?Catalog $catalog, bool $routedAway = false): array
    {
        $fields = collect($catalog?->data['fields'] ?? [])->keyBy('key');
        $profile = is_array($item['profile'] ?? null) ? $item['profile'] : [];
        $problems = [];
        $secret = [];
        $keys = [];
        $plain = [];
        $fixed = [];
        foreach ($profile as $k => $v) {
            $k = (string) $k;
            $field = $fields->get($k);
            // Without the school's field list, every value is kept as sensitive: none is shown.
            $isSensitive = $field ? (bool) ($field['sensitive'] ?? false) : true;
            $value = $v;
            if (! $field) {
                if ($catalog) {
                    $problems[] = ['code' => 'invalid_value', 'message' => 'This school has no such field.', 'key' => $k];
                }
            } elseif (! FieldRules::empty($v)) {
                [$clean, $why] = FieldRules::normalize($field, $v);
                if ($why) {
                    $problems[] = ['code' => 'invalid_value', 'message' => $why, 'key' => $k];
                    if ($isSensitive) {
                        $keys[$k] = 'reenter'; // never kept

                        continue;
                    }
                } else {
                    if ($clean !== $v) {
                        $fixed[] = $k;
                    }
                    $value = $clean;
                }
            }
            if ($isSensitive) {
                $secret[$k] = $value;
                $keys[$k] = 'on_file';
            } else {
                $plain[$k] = $value;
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
            + array_intersect_key($item, array_flip(self::LINE_KEYS));
        $refuse = function (string $code, string $message, array $extra = []) use (&$problems) {
            $problems[] = ['code' => $code, 'message' => $message] + $extra;
        };

        if (! $allowed) {
            $refuse('school_not_allowed', 'Your key may not enroll into this school.');

            return [$line, $secret, $problems, $keys, $fixed];
        }
        if (! $school || ! $catalog) {
            $refuse('unknown_school', 'This satellite has no catalog for that school.');

            return [$line, $secret, $problems, $keys, $fixed];
        }
        $type = $item['type'] ?? null;
        $courseId = isset($item['course_id']) && is_int($item['course_id']) ? $item['course_id'] : null;
        $data = $catalog->data;
        if ($routedAway) {
            // the course was named by a code this school doesn't teach: already a problem
        } elseif ($type === 'curriculum' || $type === 'bundle') {
            if (! in_array($courseId, array_map('intval', array_column($data['packages'] ?? [], 'id')), true)) {
                in_array($courseId, array_map('intval', $data['unpublished_package_ids'] ?? []), true)
                    ? $refuse('course_not_published', 'That package is not published.')
                    : $refuse('unknown_course', 'No such package at this school.');
            }
        } elseif (in_array($type, self::TYPES, true) && ($type !== 'extension' || $courseId !== null)) {
            if (! in_array($courseId, array_map('intval', array_column($data['courses'] ?? [], 'id')), true)) {
                in_array($courseId, array_map('intval', $data['unpublished_course_ids'] ?? []), true)
                    ? $refuse('course_not_published', 'That course is not published.')
                    : $refuse('unknown_course', 'No such course at this school.');
            }
        }
        // Company IDs come from LEXaiNOVA (round 5, decisions 94-95); only
        // seats need a group in NexusLMS that carries the company ID.
        if ($type === 'group_seats' && ! in_array($companyId, $this->catalogs->companyIds($catalog), true)) {
            $refuse('unknown_company', 'That company is not in the catalog.', ['key' => 'company_id']);
        }
        // Round 6: a named group must be one this DMZ knows at the school (decision 88).
        if (! empty($item['lms_group_id']) && is_int($item['lms_group_id']) && ! Group::where('school_id', $school->id)->where('lms_group_id', $item['lms_group_id'])->where('status', '!=', 'removed')->exists()) {
            $refuse('unknown_group', 'No such group at this school.', ['key' => 'lms_group_id']);
        }
        if (! empty($item['seat_id']) && empty($item['lms_group_id'])) {
            $refuse('group_required', 'A seat is named with its group (lms_group_id).', ['key' => 'lms_group_id']);
        }
        if (in_array($type, ['course', 'curriculum', 'bundle'], true)) {
            foreach ($fields as $k => $field) {
                if (! empty($field['required']) && FieldRules::empty($profile[$k] ?? null)) {
                    $refuse('missing_field', ($field['label'] ?? $k).' is required.', ['key' => (string) $k]);
                    if (! empty($field['sensitive'])) {
                        $keys[(string) $k] = 'reenter';
                    }
                }
            }
        }

        return [$line, $secret, $problems, $keys, $fixed];
    }

    public function receipt(EnrollmentRequest $r): array
    {
        $lines = OrderReviews::overlay($r, $r->results);

        return [
            'receipt' => $r->receipt,
            'idempotency_key' => $r->idempotency_key,
            'status' => OrderReviews::status($r, $lines),
            'check_again_after' => $this->checkAgainAfter($r),
            'lines' => array_map(fn ($l) => array_intersect_key($l, array_flip(['index', 'status', 'code', 'message', 'key', 'review', 'problems', 'adjusted', 'receipt'])), $lines),
        ];
    }

    /** GET /v1/enroll/orders/{key} */
    public function lookup(EnrollmentRequest $r): array
    {
        $lines = OrderReviews::overlay($r, $r->results);

        return [
            'receipt' => $r->receipt,
            'idempotency_key' => $r->idempotency_key,
            'status' => OrderReviews::status($r, $lines),
            'check_again_after' => $this->checkAgainAfter($r),
            'received_at' => $r->created_at->toIso8601ZuluString(),
            'collected_at' => $r->collected_at?->toIso8601ZuluString(),
            'completed_at' => $r->completed_at?->toIso8601ZuluString(),
            'lines' => $lines,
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
        if ($r->status === 'held') {
            return 900; // every line waits for Command Center: people, not cycles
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
