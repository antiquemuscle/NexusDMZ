<?php

namespace App\Http\Controllers\Console;

use App\Models\Invitation;
use App\Models\School;
use App\Services\ConsoleAccess;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\Invitations;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Invitations for consoles on a satellite (round 5, decisions 97-103).
 * Any console request sees the invitations in its scope (decision 103).
 * Writing, revoking and changing how long one lives need a console the
 * DMZ administrator allowed to invite (dmz:console:invites) and a named
 * user ("as") whose access rule allows invitations (decision 83).
 */
class InvitationController extends ConsoleController
{
    private function writer(Request $request): ConsoleAccess|JsonResponse
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        if (! $access->console->invites) {
            return $this->error('invitations_not_allowed', 403, ['message' => 'The DMZ administrator has not allowed this console to write invitations.']);
        }
        if (! $access->rule) {
            return $this->error('as_required', 403, ['message' => 'Name the console user (as) whose access rule allows invitations.']);
        }
        if (! $access->rule->allows('console.invitations')) {
            return $this->error('invitations_not_allowed', 403, ['user' => $access->rule->user]);
        }

        return $access;
    }

    /** Whether the request covers every school of the invitation, for its company. */
    private function sees(ConsoleAccess $access, Invitation $inv): bool
    {
        $company = $inv->company_id === Catalogs::INDEPENDENT ? null : $inv->company_id;
        $ids = School::whereIn('uid', $inv->school_uids)->pluck('id');
        if ($ids->count() !== count($inv->school_uids)) {
            return false;
        }

        return $ids->every(fn ($id) => $access->allows((int) $id, $company));
    }

    public function index(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $status = $request->query('status');
        $company = $request->query('company');
        $out = collect();
        $last = $after;
        // Read in pages until enough visible rows are found (the scope check is per invitation).
        do {
            $rows = Invitation::where('id', '>', $last)->when($company, fn ($q) => $q->where('company_id', $company))
                ->orderBy('id')->limit(500)->get();
            foreach ($rows as $inv) {
                $last = $inv->id;
                if ($this->sees($access, $inv) && (! $status || $inv->currentStatus() === $status)) {
                    $out->push($inv);
                    if ($out->count() > $limit) {
                        break 2;
                    }
                }
            }
        } while ($rows->count() === 500);

        return $this->list($out, $limit, fn (Invitation $i) => Invitations::data($i));
    }

    public function show(Request $request, string $uid)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $inv = Invitation::where('uid', $uid)->first();
        if (! $inv || ! $this->sees($access, $inv)) {
            return $this->error('not_found', 404);
        }

        return $this->ok(['data' => Invitations::data($inv)]);
    }

    public function store(Request $request, Invitations $invitations)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'invitation_id' => ['required', 'string', 'min:6', 'max:120', 'regex:/^[A-Za-z0-9._-]+$/'],
            'company_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            'email' => ['required', 'email', 'max:255'],
            'first_name' => ['nullable', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'lines' => ['required', 'array', 'min:1', 'max:50'],
            'lines.*.school_id' => ['required', 'string', 'size:26'],
            'lines.*.type' => ['required', 'in:'.implode(',', Invitations::TYPES)],
            'lines.*.course_id' => ['required', 'integer'],
            // Round 6 (decisions 88, 108): the group whose seat the enrollment takes, and the seat.
            'lines.*.lms_group_id' => ['nullable', 'integer', 'min:1'],
            'lines.*.seat_id' => ['nullable', 'string', 'regex:/^seat_[0-9a-z]{26}$/'],
            'parts' => ['nullable', 'array', 'max:50'],
            'values' => ['nullable', 'array', 'max:100'],
            'expires_at' => ['nullable', 'date', 'after:now'],
        ]);
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        [$status, $body] = $invitations->create($access->console, $access->rule->user, $request->all(), fn (int $school, ?string $company) => $access->allows($school, $company));

        return $status >= 400 ? $this->error($body['error'], $status, array_diff_key($body, ['error' => 1])) : response()->json(['format_version' => self::FORMAT_VERSION, 'data' => $body], $status);
    }

    public function revoke(Request $request, string $uid, Invitations $invitations)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            return $this->error('invalid', 422, ['message' => 'Revoking needs a reason.']);
        }
        $inv = Invitation::where('uid', $uid)->first();
        if (! $inv || ! $this->sees($access, $inv)) {
            return $this->error('not_found', 404);
        }
        if (in_array($inv->status, ['enrolled', 'partial', 'refused'], true)) {
            return $this->error('already_used', 409, ['status' => $inv->status]);
        }

        return $this->ok(['data' => Invitations::data($invitations->revoke($inv, $access->rule->user, mb_substr($reason, 0, 2000), $access->console))]);
    }

    public function update(Request $request, string $uid, Invitations $invitations)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), ['expires_at' => ['present', 'nullable', 'date', 'after:now']]);
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        $inv = Invitation::where('uid', $uid)->first();
        if (! $inv || ! $this->sees($access, $inv)) {
            return $this->error('not_found', 404);
        }
        if (! in_array($inv->status, Invitation::OPEN, true)) {
            return $this->error('not_open', 409, ['status' => $inv->currentStatus()]);
        }

        return $this->ok(['data' => Invitations::data($invitations->expire($inv, $request->input('expires_at'), $access->rule->user, $access->console))]);
    }
}
