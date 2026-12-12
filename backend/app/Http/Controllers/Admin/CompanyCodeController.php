<?php

namespace App\Http\Controllers\Admin;

use App\Models\CompanyCode;
use App\Models\Enrollment;
use App\Services\CompanyCodes;
use App\Services\Seats;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Company codes (round 8, intent/32 decisions 116-120, user 2026-12-11):
 * the first 3 letters of an EAN designate the company. The DMZ
 * administrator maps a code to a company_id at the Sun (more than one code
 * to a company allowed) and finds every enrollment by code or company.
 */
class CompanyCodeController
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q'));
        $sun = Seats::isSun();
        $codes = $sun ? CompanyCode::orderBy('code')->get() : collect();
        $counts = DB::table('enrollments')->whereNotNull('company_code')->groupBy('company_code')
            ->selectRaw('company_code, count(*) as n')->pluck('n', 'company_code');
        $unmapped = $counts->keys()->diff($codes->pluck('code'))->sort()->values();

        $enrollments = collect();
        if ($q !== '') {
            $code = strtoupper($q);
            $enrollments = Enrollment::with(['school', 'person'])
                ->where(fn ($w) => $w->where('company_code', $code)->orWhere('company_id', $q)->orWhere('ean', $q)
                    ->orWhereIn('company_code', fn ($s) => $s->select('code')->from('company_codes')->where('company_id', $q)))
                ->orderByDesc('enrolled_at')->limit(500)->get();
        }

        return view('admin.companies', compact('codes', 'counts', 'unmapped', 'enrollments', 'q', 'sun'));
    }

    public function store(Request $request, CompanyCodes $codes)
    {
        abort_unless(Seats::isSun(), 409, 'Company codes are kept at the Sun.');
        $data = $request->validate([
            'code' => ['required', 'string', 'regex:'.CompanyCodes::PATTERN],
            'company_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', 'not_in:RETAIL,INDEPENDENT,retail,independent'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['code.regex' => 'A company code is 3 letters.', 'company_id.not_in' => 'RETAIL is not a company.']);
        $code = CompanyCodes::normalize($data['code']);
        [, $changed] = $codes->set($code, $data['company_id'], $request->user()->email, null, $data['note'] ?? null);

        return back()->with('status', $changed ? "{$code} now stands for {$data['company_id']}." : "{$code} already stands for {$data['company_id']}.");
    }

    public function remove(Request $request, string $code, CompanyCodes $codes)
    {
        abort_unless(Seats::isSun(), 409, 'Company codes are kept at the Sun.');
        $reason = trim((string) $request->validate(['reason' => ['required', 'string', 'max:2000']])['reason']);
        $row = CompanyCode::where('code', strtoupper($code))->firstOrFail();
        $codes->remove($row, $request->user()->email, $reason);

        return back()->with('status', "{$row->code} no longer stands for a company.");
    }
}
