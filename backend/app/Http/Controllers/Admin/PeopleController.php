<?php

namespace App\Http\Controllers\Admin;

use App\Models\Person;
use App\Services\Purge;
use App\Support\Normalize;
use Illuminate\Http\Request;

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

    public function show(string $dmzId)
    {
        $person = Person::where('dmz_id', $dmzId)->with(['contacts', 'schoolStudents.school'])->firstOrFail();
        $enrollments = \App\Models\Enrollment::where('person_id', $person->id)->orderByDesc('enrolled_at')->get();
        $answers = \App\Models\Answer::where('person_id', $person->id)->count();

        return view('admin.person', compact('person', 'enrollments', 'answers'));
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
