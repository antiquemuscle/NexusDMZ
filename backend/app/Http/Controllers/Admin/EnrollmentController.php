<?php

namespace App\Http\Controllers\Admin;

use App\Models\Console;
use App\Models\EnrollmentRequest;
use App\Models\Group;
use App\Models\GroupSeat;
use App\Models\InboxItem;
use App\Models\Invitation;
use App\Models\Platform;
use App\Models\Report;
use App\Models\School;
use App\Models\Setting;
use Illuminate\Http\Request;

/**
 * Round 3 admin pages, read-only (changes are made with the dmz:platform:*,
 * dmz:never-change and dmz:satellite:* commands, each audited):
 * Enrollments (platforms and requests on a satellite; the per-school inbox
 * on the Sun) and Reports to review. No sensitive value is ever shown.
 */
class EnrollmentController
{
    public function index()
    {
        $schools = School::pluck('name', 'uid');
        $platforms = Platform::withCount(['keys as live_keys' => fn ($q) => $q->whereNull('revoked_at')])->orderBy('name')->get()
            ->map(fn (Platform $p) => ['platform' => $p, 'schools' => collect($p->school_uids)->map(fn ($u) => $schools[$u] ?? $u)->implode(', '),
                'last_used' => $p->keys()->max('last_used_at')]);
        $requests = EnrollmentRequest::with('platform')->orderByDesc('id')->limit(100)->get();
        $inbox = InboxItem::with(['school', 'request'])->orderByDesc('id')->limit(100)->get();
        $waiting = InboxItem::whereIn('status', ['waiting', 'at_school'])->count();

        return view('admin.enrollments', compact('platforms', 'requests', 'inbox', 'waiting'));
    }

    /** Round 5: invitations held here, consoles allowed to write them, and NexusLMS groups with their seats. */
    public function invitations(Request $request)
    {
        $status = $request->query('status');
        $invitations = Invitation::orderByDesc('id')->limit(200)->get()
            ->filter(fn (Invitation $i) => ! $status || $i->currentStatus() === $status);
        $consoles = Console::where('invites', true)->orderBy('name')->pluck('name');
        $schools = School::pluck('name', 'id');
        $groups = Group::orderBy('school_id')->orderBy('name')->get();
        $seats = GroupSeat::orderBy('lms_course_id')->get()->groupBy('group_id');

        return view('admin.invitations', compact('invitations', 'consoles', 'schools', 'groups', 'seats', 'status'));
    }

    public function reviews(Request $request)
    {
        $status = in_array($request->query('status'), ['open', 'resolved', 'all'], true) ? $request->query('status') : 'open';
        $reports = Report::with(['school', 'events'])->when($status !== 'all', fn ($q) => $q->where('status', $status))
            ->orderByDesc('id')->paginate(50)->withQueryString();
        $neverChange = (array) Setting::get(Setting::NEVER_CHANGE, []);
        $open = Report::where('status', 'open')->count();

        return view('admin.reviews', compact('reports', 'status', 'neverChange', 'open'));
    }
}
