<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\Level;
use App\Models\User;
use App\Services\Seats;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Levels (user, 2026-12-10; decision 48): the seven tiers and their tasks,
 * set on the Sun and pushed to every satellite (where they are read-only),
 * and each admin's level on this DMZ.
 */
class LevelController
{
    public function index()
    {
        return view('admin.levels', [
            'levels' => Level::orderBy('rank')->get(),
            'admins' => User::orderBy('email')->get(['id', 'name', 'email', 'level']),
            'editable' => Seats::isSun(),
        ]);
    }

    public function update(Request $request, string $code)
    {
        abort_unless(Seats::isSun(), 403, 'Levels are set on the Sun.');
        $level = Level::where('code', $code)->firstOrFail();
        $data = $request->validate([
            'name' => ['required', 'string', 'max:100'], 'persona' => ['nullable', 'string', 'max:200'], 'scope' => ['nullable', 'string', 'max:255'],
            'domain' => ['required', Rule::in(array_keys(Level::DOMAINS))], 'read_only' => ['boolean'],
            'tasks' => ['array'], 'tasks.*' => [Rule::in(array_keys(Level::TASKS))],
        ]);
        $tasks = array_values(array_intersect(array_keys(Level::TASKS), $data['tasks'] ?? []));
        if ($request->user()->level === $level->code && ! in_array('sun.levels', $tasks, true)) {
            return back()->withErrors(['tasks' => 'You can\'t take "Levels and admins" away from your own level.']);
        }
        $before = Level::state($level);
        $level->fill(['name' => $data['name'], 'persona' => $data['persona'] ?? null, 'scope' => $data['scope'] ?? null, 'domain' => $data['domain'],
            'read_only' => (bool) ($data['read_only'] ?? false), 'tasks' => $tasks])->save();
        AuditEntry::record('level_changed', "level {$level->code}", ['before' => $before, 'after' => Level::state($level)], $request->user()->email);

        return back()->with('status', "{$level->name} saved; satellites get it with the next push.");
    }

    public function store(Request $request)
    {
        abort_unless(Seats::isSun(), 403, 'Levels are set on the Sun.');
        $data = $request->validate([
            'code' => ['required', 'string', 'max:20', 'regex:/^[A-Z0-9-]+$/', 'unique:levels,code'], 'name' => ['required', 'string', 'max:100'],
            'domain' => ['required', Rule::in(array_keys(Level::DOMAINS))],
        ]);
        $level = Level::create($data + ['rank' => (int) Level::max('rank') + 1, 'tasks' => []]);
        AuditEntry::record('level_added', "level {$level->code}", Level::state($level), $request->user()->email);

        return back()->with('status', "{$level->name} added with no tasks: tick what it may do.");
    }

    public function adminLevel(Request $request, User $user)
    {
        $data = $request->validate(['level' => ['required', 'string', 'exists:levels,code']]);
        if ($user->is($request->user())) {
            return back()->withErrors(['level' => 'Another admin with "Levels and admins" changes your own level.']);
        }
        $before = $user->level;
        $user->update(['level' => $data['level']]);
        AuditEntry::record('admin_level_changed', "admin {$user->email}", ['before' => $before, 'after' => $user->level], $request->user()->email);

        return back()->with('status', "{$user->email} is now {$data['level']}.");
    }
}
