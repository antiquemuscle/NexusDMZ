<?php

namespace App\Http\Controllers\Console;

use App\Models\CompanyCode;
use App\Services\CompanyCodes;
use App\Services\ConsoleAccess;
use App\Services\Seats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Company codes for consoles (round 8, intent/32 decisions 116-120): which
 * company_id the first 3 letters of an EAN stand for. Kept at the Sun only.
 * Any console request sees the codes of the companies in its scope;
 * setting and removing need a console allowed to link companies and a
 * named user whose access rule allows links, as company links do.
 */
class CompanyCodeController extends ConsoleController
{
    private function sunOnly(): ?JsonResponse
    {
        return Seats::isSun() ? null : $this->error('sun_only', 409, ['message' => 'Company codes are kept at the Sun.']);
    }

    private function writer(Request $request): ConsoleAccess|JsonResponse
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        if (! $access->console->links) {
            return $this->error('links_not_allowed', 403, ['message' => 'The DMZ administrator has not allowed this console to link companies.']);
        }
        if (! $access->rule) {
            return $this->error('as_required', 403, ['message' => 'Name the console user (as) whose access rule allows links.']);
        }
        if (! $access->rule->allows('console.links')) {
            return $this->error('links_not_allowed', 403, ['user' => $access->rule->user]);
        }

        return $access;
    }

    private function sees(ConsoleAccess $access, string $companyId): bool
    {
        $companies = $access->companyIds();

        return $companies === null || in_array($companyId, $companies, true);
    }

    public function index(Request $request)
    {
        if ($error = $this->sunOnly()) {
            return $error;
        }
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $rows = CompanyCode::orderBy('code')
            ->when($request->query('company'), fn ($q, $c) => $q->where('company_id', $c))
            ->get()->filter(fn (CompanyCode $c) => $this->sees($access, $c->company_id))->values();

        return $this->ok(['data' => $rows->map(fn (CompanyCode $c) => CompanyCodes::data($c))->all()]);
    }

    public function store(Request $request, CompanyCodes $codes)
    {
        if ($error = $this->sunOnly()) {
            return $error;
        }
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'code' => ['required', 'string', 'regex:'.CompanyCodes::PATTERN],
            'company_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', 'not_in:RETAIL,INDEPENDENT,retail,independent'],
            'note' => ['nullable', 'string', 'max:500'],
        ], ['code.regex' => 'A company code is 3 letters.']);
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        $d = $v->validated();
        $code = CompanyCodes::normalize($d['code']);
        $existing = CompanyCode::where('code', $code)->first();
        // The request must cover the company, and the one the code stands for now.
        if (! $this->sees($access, $d['company_id']) || ($existing && ! $this->sees($access, $existing->company_id))) {
            return $this->error('outside_scope', 403);
        }
        [$row, $changed] = $codes->set($code, $d['company_id'], $access->rule->user, $access->console->name, $d['note'] ?? null);

        return response()->json(['format_version' => self::FORMAT_VERSION, 'data' => CompanyCodes::data($row->fresh())], $changed ? 201 : 200);
    }

    public function remove(Request $request, string $code, CompanyCodes $codes)
    {
        if ($error = $this->sunOnly()) {
            return $error;
        }
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            return $this->error('invalid', 422, ['message' => 'Removing a company code needs the reason.']);
        }
        $row = CompanyCode::where('code', strtoupper($code))->first();
        if (! $row || ! $this->sees($access, $row->company_id)) {
            return $this->error('not_found', 404);
        }
        $data = CompanyCodes::data($row);
        $codes->remove($row, $access->rule->user, mb_substr($reason, 0, 2000), $access->console->name);

        return $this->ok(['data' => $data + ['removed' => true]]);
    }
}
