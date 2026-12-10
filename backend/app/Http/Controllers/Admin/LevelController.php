<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\Level;
use App\Models\Satellite;
use App\Models\User;
use App\Services\Relay\Heartbeat;
use App\Services\Seats;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * The levels dashboard (user, 2026-12-10): the DMZ admin decides here what
 * each level can see and change (None / See / Change per DMZ area, and the
 * console permissions), each admin's level, and the heartbeat thresholds.
 * Levels and thresholds are set on the Sun (satellites get the levels with
 * the next push and show them read-only); admins' levels are per DMZ.
 */
class LevelController
{
    public function index()
    {
        return view('admin.levels', [
            'levels' => Level::orderBy('rank')->get(),
            'admins' => User::orderBy('email')->get(['id', 'name', 'email', 'level']),
            'onSun' => Seats::isSun(),
            'thresholds' => Heartbeat::thresholds(),
            'satellites' => Satellite::orderBy('name')->get(),
        ]);
    }

    public function save(Request $request)
    {
        $me = $request->user();
        $onSun = Seats::isSun();
        $codes = Level::pluck('code')->all();
        $data = $request->validate([
            'levels' => ['array'],
            'levels.*.name' => ['required', 'string', 'max:100'],
            'levels.*.persona' => ['nullable', 'string', 'max:200'],
            'levels.*.scope' => ['nullable', 'string', 'max:255'],
            'levels.*.domain' => ['required', Rule::in(array_keys(Level::DOMAINS))],
            'levels.*.areas' => ['array'], 'levels.*.areas.*' => ['in:none,see,change'],
            'levels.*.console' => ['array'], 'levels.*.console.*' => [Rule::in(array_keys(Level::CONSOLE))],
            'admins' => ['array'], 'admins.*' => [Rule::in($codes)],
            'warning' => ['nullable', 'integer', 'min:1'], 'critical' => ['nullable', 'integer', 'min:2'],
            'satellites' => ['array'], 'satellites.*.warning' => ['nullable', 'integer', 'min:1'], 'satellites.*.critical' => ['nullable', 'integer', 'min:2'],
        ]);

        if ($onSun) {
            $own = $data['levels'][$me->level]['areas']['sun.levels'] ?? null;
            if (isset($data['levels'][$me->level]) && $own !== 'change') {
                return back()->withErrors(['levels' => 'Keep Change on "Levels and admins" for your own level, or nobody may be left to change levels.'])->withInput();
            }
            if (($data['warning'] ?? null) && ($data['critical'] ?? null) && $data['critical'] <= $data['warning']) {
                return back()->withErrors(['critical' => 'The critical threshold must be above the alert threshold.'])->withInput();
            }
        }

        $changed = [];
        DB::transaction(function () use ($data, $onSun, $me, &$changed) {
            if ($onSun) {
                foreach (Level::all() as $level) {
                    $in = $data['levels'][$level->code] ?? null;
                    if ($in === null) {
                        continue;
                    }
                    $tasks = [];
                    foreach (Level::AREAS as $area => [, $changes]) {
                        $mode = $in['areas'][$area] ?? 'none';
                        if ($mode !== 'none') {
                            $tasks[] = $area;
                        }
                        if ($mode === 'change' && $changes) {
                            $tasks[] = "{$area}.change";
                        }
                    }
                    $tasks = array_merge($tasks, array_values(array_intersect(array_keys(Level::CONSOLE), $in['console'] ?? [])));
                    $same = collect($tasks)->sort()->values()->all() === collect($level->tasks)->sort()->values()->all();
                    $tasks = $same ? $level->tasks : $tasks; // the same tasks in another order are no change
                    $before = Level::state($level);
                    $level->fill(['name' => $in['name'], 'persona' => $in['persona'] ?? null, 'scope' => $in['scope'] ?? null, 'domain' => $in['domain'], 'tasks' => $tasks]);
                    if ($level->isDirty()) {
                        $level->save();
                        AuditEntry::record('level_changed', "level {$level->code}", ['before' => $before, 'after' => Level::state($level)], $me->email);
                        $changed[] = $level->code;
                    }
                }
                $now = Heartbeat::thresholds();
                $warning = (int) ($data['warning'] ?? $now['warning']);
                $critical = (int) ($data['critical'] ?? $now['critical']);
                if ([$warning, $critical] !== [$now['warning'], $now['critical']]) {
                    Heartbeat::setThresholds($warning, $critical);
                    $changed[] = 'heartbeat';
                }
                foreach (Satellite::all() as $sat) {
                    $in = $data['satellites'][$sat->id] ?? null;
                    if ($in === null) {
                        continue;
                    }
                    $w = $in['warning'] ?? null;
                    $c = $in['critical'] ?? null;
                    if ($w === null && $c === null) {
                        if ($sat->heartbeat_warning !== null || $sat->heartbeat_critical !== null) {
                            $sat->update(['heartbeat_warning' => null, 'heartbeat_critical' => null]);
                            AuditEntry::record('heartbeat_thresholds', "satellite {$sat->name}", ['cleared' => true], $me->email);
                            $changed[] = $sat->name;
                        }
                    } elseif ((int) $w !== $sat->heartbeat_warning || (int) $c !== $sat->heartbeat_critical) {
                        $sun = Heartbeat::thresholds();
                        Heartbeat::setThresholds((int) ($w ?? $sun['warning']), (int) ($c ?? $sun['critical']), $sat);
                        $changed[] = $sat->name;
                    }
                }
            }
            foreach (User::all() as $user) {
                $code = $data['admins'][$user->id] ?? null;
                if ($code === null || $user->is($me) || $code === $user->level) {
                    continue; // nobody changes their own level
                }
                $before = $user->level;
                $user->update(['level' => $code]);
                AuditEntry::record('admin_level_changed', "admin {$user->email}", ['before' => $before, 'after' => $code], $me->email);
                $changed[] = $user->email;
            }
        });

        return back()->with('status', $changed === [] ? 'Nothing changed.' : 'Saved'.($onSun ? '; satellites get the levels with the next push.' : '.'));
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

        return redirect()->to(url('/admin/levels').'#levels')->with('status', "{$level->name} added and sees nothing yet: choose what it may see and change.");
    }
}
