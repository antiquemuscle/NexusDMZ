<?php

namespace App\Http\Controllers\Console;

use App\Models\CompanyLink;
use App\Models\Group;
use App\Models\Person;
use App\Models\School;
use App\Services\CompanyLinks;
use App\Services\ConsoleAccess;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Company links for consoles (round 6, decision 106): LEXaiNOVA links a
 * company to a NexusLMS group or to a student. Any console request sees
 * the links in its scope; writing and removing need a console the DMZ
 * administrator allowed (dmz:console:links) and a named user whose access
 * rule allows links.
 */
class CompanyLinkController extends ConsoleController
{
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

    /** A link is seen by a request that covers its company (at its school, for a group link). */
    private function sees(ConsoleAccess $access, CompanyLink $link): bool
    {
        if ($link->school_id) {
            return $access->allows((int) $link->school_id, $link->company_id);
        }
        $companies = $access->companyIds();

        return $companies === null || in_array($link->company_id, $companies, true);
    }

    public function index(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $rows = CompanyLink::with('school')->where('id', '>', (int) $after)
            ->when($request->query('kind'), fn ($q, $k) => $q->where('kind', $k))
            ->when($request->query('company'), fn ($q, $c) => $q->where('company_id', $c))
            ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
            ->orderBy('id')->limit(2000)->get()->filter(fn ($l) => $this->sees($access, $l))->values();

        return $this->list($rows, $limit, fn (CompanyLink $l) => CompanyLinks::data($l));
    }

    public function store(Request $request, CompanyLinks $links)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'kind' => ['required', 'in:group,student'],
            'company_id' => ['required', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/', 'not_in:RETAIL,INDEPENDENT,retail,independent'],
            'school_id' => ['required_if:kind,group', 'nullable', 'string', 'size:26'],
            'lms_group_id' => ['required_if:kind,group', 'nullable', 'integer', 'min:1'],
            'dmz_student_id' => ['required_if:kind,student', 'nullable', 'string', 'max:30'],
            'note' => ['nullable', 'string', 'max:500'],
        ]);
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        $d = $v->validated();
        $company = $d['company_id'];
        $school = null;
        if ($d['kind'] === 'group') {
            $school = School::where('uid', $d['school_id'])->first();
            $group = $school ? Group::where('school_id', $school->id)->where('lms_group_id', $d['lms_group_id'])->first() : null;
            if (! $group) {
                return $this->error('unknown_group', 422, ['message' => 'No such group at this school (groups arrive from NexusLMS).']);
            }
            // The request must cover both the company and the group as it is now.
            if (! $access->allows($school->id, $company) || ! $access->allows($school->id, $group->company_id)) {
                return $this->error('outside_scope', 403);
            }
        } else {
            $person = Person::where('dmz_id', $d['dmz_student_id'])->first();
            $companies = $access->companyIds();
            $visible = $person && $access->people(DB::table('people')->where('people.id', $person->id))->exists();
            if (! $person || ! $visible) {
                return $this->error('unknown_student', 422, ['message' => 'No such student in this request\'s scope.']);
            }
            if ($companies !== null && ! in_array($company, $companies, true)) {
                return $this->error('outside_scope', 403);
            }
        }
        [$link, $new] = $links->write($d['kind'], $school, $d['kind'] === 'group' ? (int) $d['lms_group_id'] : null,
            $d['kind'] === 'student' ? $d['dmz_student_id'] : null, $company, $access->rule->user, $access->console->name, $d['note'] ?? null);

        return response()->json(['format_version' => self::FORMAT_VERSION, 'data' => CompanyLinks::data($link->fresh('school'))], $new ? 201 : 200);
    }

    public function remove(Request $request, string $uid, CompanyLinks $links)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            return $this->error('invalid', 422, ['message' => 'Removing a link needs the reason.']);
        }
        $link = CompanyLink::with('school')->where('uid', $uid)->first();
        if (! $link || ! $this->sees($access, $link)) {
            return $this->error('not_found', 404);
        }
        if ($link->status !== 'active') {
            return $this->error('not_active', 409, ['status' => $link->status]);
        }

        return $this->ok(['data' => CompanyLinks::data($links->remove($link, $access->rule->user, mb_substr($reason, 0, 2000), $access->console->name)->load('school'))]);
    }
}
