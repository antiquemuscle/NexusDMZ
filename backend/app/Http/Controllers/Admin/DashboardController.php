<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\Enrollment;
use App\Models\Event;
use App\Models\Person;
use App\Models\School;
use App\Models\SchoolStudent;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * The DMZ manager's overview (user, 2026-12-08): is everything connected and
 * flowing, what needs attention, and what happened lately. Read-only.
 */
class DashboardController
{
    /** A school that has sent before and then goes quiet this long is flagged. */
    private const QUIET_HOURS = 72;

    public function index()
    {
        $now = now();

        $tiles = [
            'schools' => School::where('status', 'active')->count(),
            'suspended' => School::where('status', '!=', 'active')->count(),
            'people' => Person::count(),
            'logins' => SchoolStudent::count(),
            'enrollments' => Enrollment::count(),
            'completed' => Enrollment::where('status', 'completed')->count(),
            'completed30' => Enrollment::where('status', 'completed')->where('status_at', '>=', $now->copy()->subDays(30))->count(),
            'answers' => DB::table('answers')->count(),
            'consoles' => Console::where('status', 'active')->count(),
        ];

        // Events received per day, last 14 days (all schools).
        $from = $now->copy()->startOfDay()->subDays(13);
        $byDay = Event::where('created_at', '>=', $from)
            ->selectRaw("to_char(created_at, 'YYYY-MM-DD') as d, count(*) as n")->groupBy('d')->pluck('n', 'd');
        $days = collect(range(0, 13))->map(function ($i) use ($from, $byDay) {
            $d = $from->copy()->addDays($i);

            return ['date' => $d, 'n' => (int) ($byDay[$d->format('Y-m-d')] ?? 0)];
        });

        // One row per school: is it sending, and is anything wrong.
        $schools = School::orderBy('name')->get()->map(function (School $s) use ($now) {
            $events = Event::where('school_id', $s->id);
            $keys = DB::table('school_keys')->where('school_id', $s->id)->whereNull('revoked_at');
            $row = [
                'school' => $s,
                'day' => (clone $events)->where('created_at', '>=', $now->copy()->subDay())->count(),
                'week' => (clone $events)->where('created_at', '>=', $now->copy()->subDays(7))->count(),
                'errors' => (clone $events)->whereNotNull('projection_error')->count(),
                'students' => SchoolStudent::where('school_id', $s->id)->count(),
                'keys' => (clone $keys)->count(),
                'key_used' => (clone $keys)->max('last_used_at'),
            ];
            $row['flags'] = array_values(array_filter([
                $s->status !== 'active' ? 'suspended' : null,
                $row['keys'] === 0 ? 'no active key' : null,
                $row['errors'] > 0 ? $row['errors'].' refused' : null,
                $s->last_event_at && $s->last_event_at->lt($now->copy()->subHours(self::QUIET_HOURS)) ? 'quiet '.$s->last_event_at->diffForHumans(null, true) : null,
            ]));

            return $row;
        });

        $attention = [
            'errors' => Event::whereNotNull('projection_error')->with('school')->latest('id')->limit(8)->get(),
            'duplicates' => SchoolStudent::whereNotNull('possible_duplicate_at')->whereNull('duplicate_resolution')->with(['person', 'school'])->latest('possible_duplicate_at')->limit(8)->get(),
            'duplicate_count' => SchoolStudent::whereNotNull('possible_duplicate_at')->whereNull('duplicate_resolution')->count(),
        ];

        $consoles = Console::orderBy('name')->get()->map(fn (Console $c) => [
            'console' => $c,
            'keys' => DB::table('console_keys')->where('console_id', $c->id)->whereNull('revoked_at')->count(),
            'scopes' => DB::table('console_scopes')->where('console_id', $c->id)->count(),
        ]);

        $recent = AuditEntry::latest('id')->limit(10)->get();
        $status = $schools->sum(fn ($r) => count($r['flags'])) + $attention['duplicate_count'] === 0 ? 'ok' : 'attention';

        return view('admin.dashboard', compact('tiles', 'days', 'schools', 'attention', 'consoles', 'recent', 'status'));
    }
}
