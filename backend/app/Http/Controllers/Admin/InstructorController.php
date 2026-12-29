<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\FieldLocation;
use App\Models\Instructor;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Instructors on the instructor DMZ (EXEC-OPS, area field.instructors):
 * add one, suspend or restore, unlock, and give a new setup link (which
 * also resets a lost authenticator).
 */
class InstructorController
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $instructors = Instructor::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('name', 'ilike', "%{$q}%")->orWhere('email', 'ilike', "%{$q}%")->orWhere('licence_no', 'ilike', "%{$q}%")->orWhere('ltc_licence_no', 'ilike', "%{$q}%")))
            ->with('locations')->orderBy('name')->paginate(50)->withQueryString();

        return view('admin.instructors', ['instructors' => $instructors, 'q' => $q,
            'locations' => FieldLocation::where('active', true)->orderBy('company_code')->orderBy('name')->get(),
            'canDispatch' => $request->user()->allows('field.dispatch.change')]);
    }

    public function store(Request $request)
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255', Rule::unique('instructors', 'email')],
            'licence_no' => ['nullable', 'string', 'max:40'],
            'ltc_licence_no' => ['nullable', 'string', 'max:40'],
            'type' => ['required', Rule::in(Instructor::TYPES)],
        ]);
        $data['email'] = strtolower(trim($data['email']));
        $i = Instructor::create($data);
        $link = $i->issueSetupLink();
        AuditEntry::record('instructor_added', "instructor {$i->uid}", ['type' => $i->type, 'licence_no' => $i->licence_no, 'ltc_licence_no' => $i->ltc_licence_no]);

        return redirect()->route('admin.instructors')->with('setup_link', ['name' => $i->name, 'link' => $link]);
    }

    public function update(Request $request, Instructor $instructor)
    {
        $action = $request->validate(['action' => ['required', Rule::in(['suspend', 'restore', 'unlock', 'setup_link'])]])['action'];
        switch ($action) {
            case 'suspend':
                $instructor->forceFill(['status' => 'suspended'])->save();
                $instructor->sessions()->whereNull('ended_at')->update(['ended_at' => now()]);
                break;
            case 'restore':
                $instructor->forceFill(['status' => 'active'])->save();
                break;
            case 'unlock':
                $instructor->forceFill(['failed_attempts' => 0, 'locked_until' => null, 'lookup_locked_at' => null])->save();
                break;
            case 'setup_link':
                $link = $instructor->issueSetupLink();
                AuditEntry::record('instructor_setup_link', "instructor {$instructor->uid}", ['note' => 'password and authenticator reset']);

                return back()->with('setup_link', ['name' => $instructor->name, 'link' => $link]);
        }
        AuditEntry::record("instructor_{$action}", "instructor {$instructor->uid}");

        return back()->with('status', match ($action) {
            'suspend' => "{$instructor->name} is suspended and signed out everywhere.", 'restore' => "{$instructor->name} is active again.", default => "{$instructor->name} is unlocked."
        });
    }
}
