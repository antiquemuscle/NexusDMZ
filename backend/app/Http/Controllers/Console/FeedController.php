<?php

namespace App\Http\Controllers\Console;

use App\Services\ConsoleAccess;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * GET /v1/console/feed?after=<position>: everything this console may see
 * that changed after that position, oldest first (decision 28: consoles
 * request; the DMZ never calls out).
 *
 * "position" in the answer is where to continue from. When the page isn't
 * full it is the newest position on the whole feed at the time, so a
 * console with narrow access doesn't scan the same rows again, and a
 * console asking from far beyond the end (to learn the current position)
 * gets the real one. That is safe because positions commit in order
 * (App\Services\Feed).
 */
class FeedController extends ConsoleController
{
    public function index(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);

        $newest = (int) DB::table('feed')->max('id');
        $q = DB::table('feed')
            ->leftJoin('schools', 'schools.id', '=', 'feed.school_id')
            ->where('feed.id', '>', $after)->where('feed.id', '<=', $newest)
            ->orderBy('feed.id')->limit($limit + 1)
            ->select('feed.*', 'schools.uid as school_uid');
        self::visible($q, $access);
        $rows = $q->get();

        $more = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $position = $more ? $rows->last()->id : $newest; // also brings back a console that asked from beyond the end

        return $this->ok([
            'items' => $rows->map(fn ($r) => [
                'position' => $r->id,
                'type' => $r->type,
                'occurred_at' => self::time($r->occurred_at),
                'school' => $r->school_uid,
                'dmz_student_id' => $r->dmz_id,
                'company_id' => $r->company_id,
                'data' => json_decode($r->data, true) ?: (object) [],
            ])->values()->all(),
            'position' => $position,
            'more' => $more,
        ]);
    }

    /**
     * Purges go to every console (they carry only the student ID). A
     * student's names go where any of their records is visible. Everything
     * else by its school and company.
     */
    private static function visible(Builder $q, ConsoleAccess $access): void
    {
        $person = '(select p.id from people p where p.dmz_id = feed.dmz_id)';
        $q->where(function (Builder $w) use ($access, $person) {
            $w->where('feed.type', 'student.purged')
                ->orWhere(fn (Builder $s) => $s->where('feed.type', 'student.updated')
                    ->whereExists(fn (Builder $e) => $access->people($e->selectRaw('1')->from('people')->whereColumn('people.dmz_id', 'feed.dmz_id'))))
                // Round 11: a login switched off or on, where the student is visible and the school is in a scope.
                ->orWhere(fn (Builder $s) => $s->where('feed.type', 'student.status')
                    ->when(! $access->scopes->contains(fn ($sc) => $sc->school_id === null), fn ($s) => $s->whereIn('feed.school_id', $access->scopes->pluck('school_id')->all()))
                    ->whereExists(fn (Builder $e) => $access->people($e->selectRaw('1')->from('people')->whereColumn('people.dmz_id', 'feed.dmz_id'))))
                ->orWhere(fn (Builder $r) => $access->records(
                    $r->whereNotIn('feed.type', ['student.purged', 'student.updated', 'student.status']),
                    'feed.school_id', 'feed.company_id', $person,
                    // A license (user, 2026-12-14) shows while the student shares it; a withdrawal carries only its ID.
                    "(case when feed.type like 'license.%' then (coalesce((select l.shared from licenses l where l.school_id = feed.school_id and l.lms_license_id = (feed.data->>'lms_license_id')::bigint), false) or (feed.data->>'withdrawn') = 'true')"
                    ." else (select e.shared from enrollments e where e.school_id = feed.school_id and e.lms_enrollment_id = (feed.data->>'lms_enrollment_id')::bigint) end)",
                ));
        });
    }
}
