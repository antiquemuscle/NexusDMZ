<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\Event;
use App\Models\School;
use App\Models\SchoolKey;
use App\Services\Keys;
use Illuminate\Http\Request;

/** Schools: connect a NexusLMS school, its keys, and what it has sent. */
class SchoolController
{
    public function index()
    {
        $schools = School::withCount(['students', 'keys as live_keys' => fn ($q) => $q->whereNull('revoked_at')])->orderBy('name')->get();

        return view('admin.schools', compact('schools'));
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'uid' => ['required', 'regex:/^[0-9a-z]{26}$/', 'unique:schools,uid'],
            'name' => ['required', 'string', 'max:255'],
        ], ['uid.regex' => 'The school ID is 26 lower-case letters and digits, from NexusLMS School Settings.']);
        $school = School::create($data);
        AuditEntry::record('school_added', "school {$school->uid}", ['name' => $school->name]);

        return redirect()->route('admin.schools.show', $school)->with('status', "{$school->name} is connected. Issue it a key next.");
    }

    public function show(School $school)
    {
        $keys = $school->keys()->orderByDesc('id')->get();
        $events = Event::where('school_id', $school->id)->orderByDesc('id')->limit(25)->get();
        $counts = [
            'students' => $school->students()->count(),
            'events' => Event::where('school_id', $school->id)->count(),
            'waiting' => Event::where('school_id', $school->id)->whereNull('projected_at')->whereNull('projection_error')->count(),
            'errors' => Event::where('school_id', $school->id)->whereNotNull('projection_error')->count(),
        ];

        return view('admin.school', compact('school', 'keys', 'events', 'counts'));
    }

    public function issueKey(Request $request, School $school, Keys $keys)
    {
        $label = $request->validate(['label' => ['nullable', 'string', 'max:100']])['label'] ?? null;
        try {
            $issued = $keys->issue($school, $label);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['key' => $e->getMessage()]);
        }

        // Shown once, on the next page only.
        return back()->with('new_key', ['key_id' => $issued['key']->key_id, 'secret' => $issued['secret']]);
    }

    public function revokeKey(School $school, SchoolKey $key, Keys $keys)
    {
        abort_unless($key->school_id === $school->id, 404);
        $keys->revoke($key);

        return back()->with('status', "Key {$key->key_id} revoked.");
    }

    public function status(Request $request, School $school)
    {
        $status = $request->validate(['status' => ['required', 'in:active,suspended']])['status'];
        $school->update(['status' => $status]);
        AuditEntry::record('school_'.$status, "school {$school->uid}");

        return back()->with('status', $status === 'active' ? 'The school can send again.' : 'The school is suspended: its requests are refused.');
    }
}
