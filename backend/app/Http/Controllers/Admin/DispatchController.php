<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\FieldLocation;
use App\Models\FieldOffer;
use App\Models\Instructor;
use App\Services\Field\Dispatch;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/** Dispatch and locations on the instructor DMZ (area field.dispatch). */
class DispatchController
{
    public function index(Dispatch $dispatch)
    {
        $known = FieldLocation::where('active', true)->pluck('name')->map(fn ($n) => mb_strtolower($n))->all();

        return view('admin.dispatch', [
            'waiting' => $dispatch->waiting(),
            'known' => $known,
            'proposed' => FieldOffer::with(['location.instructors', 'students.enrollment'])->where('status', 'proposed')->orderBy('session_date')->get(),
            'claimed' => FieldOffer::with(['location', 'instructor', 'students'])->where('status', 'claimed')->where('session_date', '>=', now()->subDays(14)->toDateString())->orderBy('session_date')->get(),
        ]);
    }

    public function group(Request $request, Dispatch $dispatch)
    {
        $r = $dispatch->group($request->user()->email);
        $msg = "{$r['offers']} proposed ".($r['offers'] === 1 ? 'class' : 'classes')." for {$r['students']} ".($r['students'] === 1 ? 'student' : 'students').'.';
        if ($r['no_location']) {
            $msg .= ' Not placed (no known location among their choices): '.implode(', ', $r['no_location']).'.';
        }

        return back()->with('status', $msg);
    }

    public function cancel(FieldOffer $offer)
    {
        abort_unless($offer->status === 'proposed', 409, 'Only a proposed class can be cancelled here.');
        $offer->update(['status' => 'cancelled']);
        AuditEntry::record('offer_cancelled', "offer {$offer->uid}");

        return back()->with('status', 'The proposed class is cancelled; its students wait for the next grouping.');
    }

    public function locations()
    {
        return view('admin.locations', ['locations' => FieldLocation::withCount('instructors')->orderByRaw('uid is null')->orderBy('company_code')->orderBy('name')->get()]);
    }

    public function addLocation(Request $request)
    {
        // Round 10: hubs come from the Sun; adding a local location is kept for the command line only.
        abort(409, 'Hubs come from the Sun: each company keeps its list through its LEXaiNOVA console.');
        $data = $request->validate(['name' => ['required', 'string', 'max:120']]);
        if (FieldLocation::byName($data['name'])) {
            return back()->withErrors(['name' => 'That location is already on the list.']);
        }
        $l = FieldLocation::create(['name' => trim($data['name'])]);
        AuditEntry::record('location_added', "location {$l->name}");

        return back()->with('status', "{$l->name} added.");
    }

    public function updateLocation(Request $request, FieldLocation $location)
    {
        $data = $request->validate(['active' => ['required', 'boolean']]);
        abort_if($location->uid !== null, 409, 'A hub is kept by its company through the Sun.');
        $location->update(['active' => (bool) $data['active']]);
        AuditEntry::record($location->active ? 'location_restored' : 'location_retired', "location {$location->name}");

        return back()->with('status', $location->active ? "{$location->name} is in use again." : "{$location->name} is no longer used for new classes.");
    }

    public function assign(Request $request, Instructor $instructor)
    {
        $data = $request->validate(['locations' => ['array'], 'locations.*' => ['integer', Rule::exists('field_locations', 'id')]]);
        $ids = $data['locations'] ?? [];
        $instructor->locations()->sync($ids);
        AuditEntry::record('instructor_locations', "instructor {$instructor->uid}", ['locations' => FieldLocation::whereIn('id', $ids)->pluck('name')->all()]);

        return back()->with('status', "{$instructor->name}’s locations are saved.");
    }
}
