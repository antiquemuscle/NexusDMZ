<?php

namespace App\Http\Controllers\Admin;

use App\Models\Hub;
use App\Models\Satellite;
use App\Services\Hubs;
use App\Services\Seats;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * Range hubs (intent/32 round 10, decisions 126-140). Each company code's
 * list is kept in its satellite by the LEXaiNOVA console; the Sun keeps
 * every list and the RETAIL default list. On the Sun the DMZ administrator
 * can keep any list (audited, sent back down like a console's change); on a
 * satellite the page shows what is held there.
 */
class HubController
{
    public function index(Request $request)
    {
        $sun = Seats::isSun();
        $showRemoved = $request->boolean('removed');
        $hubs = Hub::when(! $showRemoved, fn ($q) => $q->where('status', 'active'))
            ->orderByRaw('company_code = ? desc', [Hub::RETAIL])->orderBy('company_code')->orderBy('name')->get()->groupBy('company_code');
        // On the Sun: which satellite keeps each code's list.
        $keptBy = [];
        if ($sun) {
            foreach (Satellite::where('kind', 'satellite')->whereNotNull('company_codes')->orderBy('name')->get() as $s) {
                foreach ($s->company_codes as $c) {
                    $keptBy[$c][] = $s->name;
                }
            }
        }
        $designation = $sun ? null : Hubs::designation();

        return view('admin.hubs', compact('hubs', 'sun', 'keptBy', 'designation', 'showRemoved'));
    }

    public function store(Request $request, Hubs $hubs)
    {
        abort_unless(Seats::isSun(), 409, 'On a satellite, the company’s console keeps its list.');
        $data = $request->validate([
            'company_code' => ['required', 'string', 'regex:/^([A-Za-z]{3}|RETAIL|retail)$/'],
        ] + $this->rules(), ['company_code.regex' => 'A company code is 3 letters, or RETAIL for the default list.']);
        $code = Hubs::code($data['company_code']);
        if (Hubs::nameTaken($code, $data['name'], $data['town'])) {
            return back()->withErrors(['name' => "The {$code} list already has a hub with that name in {$data['town']}."])->withInput();
        }
        $hub = $hubs->create($code, $data, $request->user()->email);

        return back()->with('status', "{$hub->name} added to the {$code} list.");
    }

    public function update(Request $request, string $uid, Hubs $hubs)
    {
        abort_unless(Seats::isSun(), 409, 'On a satellite, the company’s console keeps its list.');
        $hub = Hub::where('uid', $uid)->where('status', 'active')->firstOrFail();
        $data = $request->validate($this->rules());
        if (Hubs::nameTaken($hub->company_code, $data['name'], $data['town'], $hub->id)) {
            return back()->withErrors(['name' => "The {$hub->company_code} list already has a hub with that name in {$data['town']}."]);
        }
        $data['name'] = trim($data['name']);
        $data['town'] = trim($data['town']);
        $hubs->update($hub, $data, $request->user()->email);

        return back()->with('status', "{$hub->name} saved.");
    }

    public function remove(Request $request, string $uid, Hubs $hubs)
    {
        abort_unless(Seats::isSun(), 409, 'On a satellite, the company’s console keeps its list.');
        $hub = Hub::where('uid', $uid)->where('status', 'active')->firstOrFail();
        $reason = trim((string) $request->validate(['reason' => ['required', 'string', 'max:2000']])['reason']);
        $hubs->remove($hub, $request->user()->email, $reason);

        return back()->with('status', "{$hub->name} removed from the {$hub->company_code} list. It leaves students' open choices; no email is sent.");
    }

    private function rules(): array
    {
        return [
            'name' => ['required', 'string', 'min:2', 'max:120'],
            'town' => ['required', 'string', 'min:2', 'max:120'],
            'kind' => ['required', Rule::in(Hub::KINDS)],
            'address' => ['nullable', 'string', 'max:2000'],
            'msa_reference' => ['nullable', 'string', 'max:120'],
            'note' => ['nullable', 'string', 'max:2000'],
        ];
    }
}
