<?php

namespace App\Http\Controllers\Console;

use App\Models\Catalog;
use App\Models\OrderReview;
use App\Services\ConsoleAccess;
use App\Services\Enroll\EnrollmentIntake;
use App\Services\Enroll\OrderReviews;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Order review for Command Center (user, 2026-12-19; nexusdmz
 * docs/api/console.md 13). Lines held at this DMZ, read with every
 * problem and the line as received (never a sensitive value: those show
 * as on file, or as to be entered again), then resubmitted with
 * corrections or rejected with a reason. Needs a console the DMZ
 * administrator allowed to add enrollments (dmz:console:students) and a
 * named user ("as") whose access rule allows students.
 */
class ReviewController extends ConsoleController
{
    private function reviewer(Request $request): ConsoleAccess|JsonResponse
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        if (! $access->console->students) {
            return $this->error('students_not_allowed', 403, ['message' => 'The DMZ administrator has not allowed this console to add enrollments.']);
        }
        if (! $access->rule) {
            return $this->error('as_required', 403, ['message' => 'Name the console user (as) whose access rule allows students.']);
        }
        if (! $access->rule->allows('console.students')) {
            return $this->error('students_not_allowed', 403, ['user' => $access->rule->user]);
        }

        return $access;
    }

    private function query(ConsoleAccess $access)
    {
        return $access->records(DB::table('order_reviews')->select('order_reviews.id'),
            'order_reviews.school_id', 'order_reviews.company_id', 'null', null, 'order_reviews.company_code');
    }

    private function find(ConsoleAccess $access, string $uid): ?OrderReview
    {
        $id = $this->query($access)->where('order_reviews.uid', $uid)->value('order_reviews.id');

        return $id ? OrderReview::with(['school', 'platform', 'request'])->find($id) : null;
    }

    /** GET /v1/console/reviews?status=open|closed */
    public function index(Request $request)
    {
        $access = $this->reviewer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $status = $request->query('status', 'open');
        $ids = $this->query($access)->where('order_reviews.id', '>', $after)
            ->when($status === 'open', fn ($q) => $q->where('order_reviews.status', OrderReview::OPEN))
            ->when($status === 'closed', fn ($q) => $q->whereIn('order_reviews.status', OrderReview::CLOSED))
            ->orderBy('order_reviews.id')->limit($limit + 1)->pluck('order_reviews.id');
        $rows = OrderReview::with(['school', 'platform', 'request'])->whereIn('id', $ids)->orderBy('id')->get();

        return $this->list($rows, $limit, fn (OrderReview $o) => self::data($o, false));
    }

    public function show(Request $request, string $uid)
    {
        $access = $this->reviewer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $review = $this->find($access, $uid);

        return $review ? $this->ok(['data' => self::data($review, true)]) : $this->error('not_found', 404);
    }

    /**
     * POST /v1/console/reviews/{uid}/resubmit {line?, profile?, note?}: the
     * line as received with these changes (null clears a value), checked
     * like any order line. Still wrong: 422 with every problem, nothing
     * sent. Right: a new order for the platform, on its way to the school.
     */
    public function resubmit(Request $request, string $uid, OrderReviews $reviews)
    {
        $access = $this->reviewer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $review = $this->find($access, $uid);
        if (! $review) {
            return $this->error('not_found', 404);
        }
        $changes = $request->input('line', []);
        $profileChanges = $request->input('profile', []);
        if (! is_array($changes) || ! is_array($profileChanges)) {
            return $this->error('invalid', 422, ['message' => 'line and profile are objects of the values to change.']);
        }
        [$status, $answer] = $reviews->resubmit($review, $changes, $profileChanges, $access->rule->user, (string) $request->input('note', ''));
        if ($status !== 202) {
            return $this->error($answer['error'] ?? 'invalid', $status, array_diff_key($answer, ['error' => 1]));
        }

        return response()->json(['format_version' => self::FORMAT_VERSION, 'data' => self::data($review->fresh(['school', 'platform', 'request']), true), 'order' => $answer], 202);
    }

    /** POST /v1/console/reviews/{uid}/reject {reason}: the line is not enrolled. */
    public function reject(Request $request, string $uid, OrderReviews $reviews)
    {
        $access = $this->reviewer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            return $this->error('invalid', 422, ['message' => 'Rejecting needs a reason.']);
        }
        $review = $this->find($access, $uid);
        if (! $review) {
            return $this->error('not_found', 404);
        }
        if (! $review->isOpen()) {
            return $this->error('closed', 409, ['status' => $review->status]);
        }
        $reviews->close($review, 'rejected', $access->rule->user, mb_substr($reason, 0, 5000));

        return $this->ok(['data' => self::data($review->fresh(['school', 'platform', 'request']), true)]);
    }

    /** A review as consoles read it. Never a sensitive value. */
    public static function data(OrderReview $o, bool $full): array
    {
        $line = $o->line;
        $data = [
            'uid' => $o->uid,
            'status' => $o->status,
            'stage' => $o->stage,
            'order_id' => $o->order_id,
            'receipt' => $o->request?->receipt,
            'platform' => $o->platform?->name,
            'received_at' => $o->request?->created_at?->toIso8601ZuluString(),
            'school' => $o->school ? ['uid' => $o->school->uid, 'name' => $o->school->name] : null,
            'company_id' => $o->company_id,
            'email' => $line['email'] ?? null,
            'first_name' => $line['first_name'] ?? null,
            'last_name' => $line['last_name'] ?? null,
            'problems' => $o->problems,
            'resolved_by' => $o->resolved_by,
            'resolution' => $o->resolution,
            'resolved_at' => $o->resolved_at?->toIso8601ZuluString(),
            'new_receipt' => $o->new_receipt,
        ];
        if (! $full) {
            return $data;
        }
        $fields = collect($o->school_id ? (Catalog::where('school_id', $o->school_id)->value('data')['fields'] ?? []) : [])->keyBy('key');

        return $data + [
            'line' => array_intersect_key($line, array_flip(EnrollmentIntake::LINE_KEYS)),
            'profile' => (object) ($line['profile'] ?? []),
            'adjusted' => $o->adjusted ?? [],
            'sensitive' => collect($o->sensitive_keys ?? [])->map(fn ($state, $key) => [
                'key' => $key,
                'label' => $fields->get($key)['label'] ?? $key,
                'status' => $state,
                'note' => $state === 'reenter' ? 'Needs to be re-entered.' : 'On file; not shown.',
            ])->values()->all(),
            // The school's fields, for the correction form.
            'fields' => $fields->map(fn ($f) => array_intersect_key($f, array_flip(['key', 'label', 'type', 'options', 'format', 'required', 'sensitive', 'acknowledgement'])))->values()->all(),
        ];
    }
}
