<?php

namespace App\Http\Controllers\Admin;

use App\Models\Catalog;
use App\Models\OrderReview;
use App\Services\Enroll\EnrollmentIntake;
use App\Services\Enroll\OrderReviews;
use Illuminate\Http\Request;

/**
 * Order reviews (user, 2026-12-19): the order lines held at this DMZ, worked
 * by its admins (area "Order reviews") the same way Command Center does
 * through the console API: correct and resubmit, or reject with a reason.
 * Sensitive values are never shown: one on file is kept unless a new one
 * is typed; one marked "re-enter" must be typed. Every step is audited
 * under the admin.
 */
class OrderReviewController
{
    public function index(Request $request)
    {
        $status = in_array($request->query('status'), ['open', 'closed'], true) ? $request->query('status') : 'open';
        $reviews = OrderReview::with(['school', 'platform', 'request'])
            ->when($status === 'open', fn ($q) => $q->where('status', OrderReview::OPEN), fn ($q) => $q->whereIn('status', OrderReview::CLOSED))
            ->orderByDesc('id')->paginate(50)->withQueryString();
        $open = OrderReview::where('status', OrderReview::OPEN)->count();

        return view('admin.order-reviews', compact('reviews', 'status', 'open'));
    }

    public function show(string $uid)
    {
        $review = OrderReview::with(['school', 'platform', 'request'])->where('uid', $uid)->firstOrFail();
        $fields = collect($review->school_id ? (Catalog::where('school_id', $review->school_id)->value('data')['fields'] ?? []) : [])->values();
        $problemKeys = collect($review->problems)->pluck('key')->filter()->all();

        return view('admin.order-review', compact('review', 'fields', 'problemKeys'));
    }

    public function resubmit(Request $request, string $uid, OrderReviews $reviews)
    {
        $review = OrderReview::with(['platform', 'request'])->where('uid', $uid)->firstOrFail();
        $fields = collect($review->school_id ? (Catalog::where('school_id', $review->school_id)->value('data')['fields'] ?? []) : [])->keyBy('key');

        $line = [];
        foreach ((array) $request->input('line', []) as $k => $v) {
            if (in_array($k, EnrollmentIntake::LINE_KEYS, true)) {
                $line[$k] = is_string($v) && trim($v) === '' ? null : $v;
            }
        }
        $profile = [];
        foreach ((array) $request->input('profile', []) as $k => $v) {
            $field = $fields->get($k);
            $blank = $v === null || (is_string($v) && trim($v) === '') || $v === [];
            if ($field && ! empty($field['sensitive'])) {
                if (! $blank) {
                    $profile[$k] = $v; // typed: replaces the one on file
                }

                continue; // left blank: the one on file stays (one to re-enter stays missing, and is reported)
            }
            if (($field['type'] ?? null) === 'yes_no' || ! empty($field['acknowledgement'])) {
                $profile[$k] = $blank ? null : $v === '1';

                continue;
            }
            $profile[$k] = $blank ? null : $v;
        }

        [$status, $answer] = $reviews->resubmit($review, $line, $profile, $request->user()->email, (string) $request->input('note', ''));
        if ($status === 202) {
            return redirect()->route('admin.order-reviews.show', $uid)->with('status', "Resubmitted as {$answer['receipt']}: on its way to the school.");
        }
        $problems = $answer['problems'] ?? [['message' => $answer['message'] ?? $answer['error'] ?? 'Not sent.']];

        // What was typed comes back to the form, except sensitive values (never kept in the session).
        $input = $request->except('_token');
        foreach ($fields->filter(fn ($f) => ! empty($f['sensitive']))->keys() as $k) {
            unset($input['profile'][$k]);
        }

        return redirect()->route('admin.order-reviews.show', $uid)->withInput($input)
            ->with('problems', $problems)->with('status', 'Not sent: the line still has problems.');
    }

    public function reject(Request $request, string $uid, OrderReviews $reviews)
    {
        $review = OrderReview::where('uid', $uid)->firstOrFail();
        $reason = trim((string) $request->input('reason', ''));
        if ($reason === '') {
            return redirect()->route('admin.order-reviews.show', $uid)->with('status', 'Rejecting needs a reason.');
        }
        if (! $review->isOpen()) {
            return redirect()->route('admin.order-reviews.show', $uid)->with('status', 'This review is already closed.');
        }
        $reviews->close($review, 'rejected', $request->user()->email, mb_substr($reason, 0, 5000));

        return redirect()->route('admin.order-reviews.show', $uid)->with('status', 'Rejected: the line is not enrolled.');
    }
}
