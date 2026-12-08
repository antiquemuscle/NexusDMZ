<?php

namespace App\Http\Controllers\Admin;

use App\Models\Enrollment;
use App\Models\Event;
use App\Models\Person;
use App\Models\RecordView;
use App\Services\Purge;
use App\Support\Normalize;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/** People: find a student, see their logins and records, purge (decision 27). */
class PeopleController
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $people = collect();
        if ($q !== '') {
            $name = Normalize::name($q);
            $people = Person::query()
                ->where(fn ($w) => $w->where('dmz_id', $q)
                    ->orWhereRaw("(first_key || ' ' || last_key) like ?", ['%'.$name.'%'])
                    ->orWhereHas('contacts', fn ($c) => $c->where('value', Normalize::email($q) ?? Normalize::phone($q) ?? $q)))
                ->withCount('schoolStudents')->orderBy('last_key')->limit(50)->get();
        }

        return view('admin.people', compact('people', 'q'));
    }

    /**
     * The student record (user, 2026-12-08): everything the DMZ holds about one
     * person, by school, and who has opened it. Opening it is itself recorded.
     */
    public function show(string $dmzId)
    {
        $person = Person::where('dmz_id', $dmzId)->with(['contacts', 'schoolStudents.school'])->firstOrFail();
        RecordView::note($person->dmz_id);

        $enrollments = Enrollment::where('person_id', $person->id)->with('school')->orderByDesc('enrolled_at')->get();
        $history = DB::table('enrollment_history')->whereIn('enrollment_id', $enrollments->pluck('id'))->orderBy('at')->get()->groupBy('enrollment_id');
        $answerStats = DB::table('answers')->where('person_id', $person->id)
            ->selectRaw("school_id, lms_enrollment_id, kind, count(*) as n, sum(case when correct then 1 else 0 end) as ok")
            ->groupBy('school_id', 'lms_enrollment_id', 'kind')->get()
            ->groupBy(fn ($r) => $r->school_id.':'.$r->lms_enrollment_id);
        $answers = DB::table('answers')->where('person_id', $person->id)->count();
        $groups = DB::table('group_memberships as m')->join('groups as g', 'g.id', '=', 'm.group_id')->join('schools as s', 's.id', '=', 'm.school_id')
            ->leftJoin('companies as c', 'c.company_id', '=', 'g.company_id')
            ->where('m.person_id', $person->id)->orderByDesc('m.joined_at')
            ->get(['s.name as school', 'g.name as group', 'g.company_id', 'c.name as company', 'm.joined_at', 'm.left_at']);
        $permissions = DB::table('permissions as pm')->leftJoin('companies as c', 'c.company_id', '=', 'pm.company_id')
            ->where('pm.person_id', $person->id)->orderByDesc('pm.granted_at')->get(['pm.company_id', 'c.name as company', 'pm.granted_at', 'pm.withdrawn_at']);
        $events = Event::where('dmz_id', $person->dmz_id)->with('school')->latest('occurred_at')->limit(30)->get();
        $views = RecordView::where('dmz_id', $person->dmz_id)->latest('id')->limit(20)->get();

        return view('admin.person', compact('person', 'enrollments', 'history', 'answerStats', 'answers', 'groups', 'permissions', 'events', 'views'));
    }

    public function purge(Request $request, string $dmzId, Purge $purge)
    {
        $data = $request->validate([
            'reason' => ['required', 'string', 'min:5', 'max:1000'],
            'confirm' => ['required', 'in:'.$dmzId],
        ], ['confirm.in' => 'Type the DMZ ID exactly to confirm.']);
        $counts = $purge->person($dmzId, trim($data['reason']));

        return redirect()->route('admin.people')->with('status', "{$dmzId} was purged (".array_sum($counts).' records).');
    }
}
