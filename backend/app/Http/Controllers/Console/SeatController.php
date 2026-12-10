<?php

namespace App\Http\Controllers\Console;

use App\Models\Group;
use App\Models\Seat;
use App\Services\ConsoleAccess;
use App\Services\Seats;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Seats for consoles (round 6, intent/32 decisions 81-91, 104-110). Any
 * console request sees the seats of the groups in its scope. Issuing and
 * revoking need a console the DMZ administrator allowed (dmz:console:seats)
 * and a named user ("as") whose access rule allows seats (decision 83);
 * either travels to NexusLMS like an enrollment.
 */
class SeatController extends ConsoleController
{
    private function writer(Request $request): ConsoleAccess|JsonResponse
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        if (! $access->console->seats) {
            return $this->error('seats_not_allowed', 403, ['message' => 'The DMZ administrator has not allowed this console to issue seats.']);
        }
        if (! $access->rule) {
            return $this->error('as_required', 403, ['message' => 'Name the console user (as) whose access rule allows seats.']);
        }
        if (! $access->rule->allows('console.seats')) {
            return $this->error('seats_not_allowed', 403, ['user' => $access->rule->user]);
        }

        return $access;
    }

    private function sees(ConsoleAccess $access, Seat $seat): bool
    {
        return $access->allows((int) $seat->school_id, Group::where('school_id', $seat->school_id)->where('lms_group_id', $seat->lms_group_id)->value('company_id'));
    }

    public function index(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $out = collect();
        $last = (int) $after;
        do {
            $rows = Seat::with('school')->where('id', '>', $last)
                ->when($request->query('lms_group_id'), fn ($q, $g) => $q->where('lms_group_id', (int) $g))
                ->when($request->query('status'), fn ($q, $s) => $q->where('status', $s))
                ->when($request->query('course_id'), fn ($q, $c) => $q->where('lms_course_id', (int) $c))
                ->orderBy('id')->limit(500)->get();
            foreach ($rows as $seat) {
                $last = $seat->id;
                if ($this->sees($access, $seat)) {
                    $out->push($seat);
                    if ($out->count() > $limit) {
                        break 2;
                    }
                }
            }
        } while ($rows->count() === 500);

        return $this->list($out, $limit, fn (Seat $s) => Seats::data($s));
    }

    public function show(Request $request, string $uid)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $seat = Seat::with('school')->where('uid', $uid)->first();
        if (! $seat || ! $this->sees($access, $seat)) {
            return $this->error('not_found', 404);
        }

        return $this->ok(['data' => Seats::data($seat) + ['history' => Seats::history($seat)]]);
    }

    public function store(Request $request, Seats $seats)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'request_id' => ['required', 'string', 'min:6', 'max:100', 'regex:/^[A-Za-z0-9._-]+$/'],
            'school_id' => ['required', 'string', 'size:26'],
            'lms_group_id' => ['required', 'integer', 'min:1'],
            'course_id' => ['required', 'integer', 'min:1'],
            'quantity' => ['required', 'integer', 'min:1', 'max:1000'],
            'note' => ['nullable', 'string', 'max:255'],
        ]);
        if ($v->fails()) {
            return $this->error('invalid', 422, ['errors' => $v->errors()->toArray()]);
        }
        [$status, $body] = $seats->issue($access, $v->validated());

        return $status >= 400 ? $this->error($body['error'], $status, array_diff_key($body, ['error' => 1])) : response()->json(['format_version' => self::FORMAT_VERSION, 'data' => $body], $status);
    }

    public function revoke(Request $request, string $uid, Seats $seats)
    {
        $access = $this->writer($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $reason = trim((string) $request->input('reason'));
        if ($reason === '') {
            return $this->error('invalid', 422, ['message' => 'Revoking a seat needs the reason, for the audit (decision 109).']);
        }
        $seat = Seat::with('school')->where('uid', $uid)->first();
        if (! $seat || ! $this->sees($access, $seat)) {
            return $this->error('not_found', 404);
        }
        [$status, $body] = $seats->revoke($access, $seat, $reason);

        return $status >= 400 ? $this->error($body['error'], $status, array_diff_key($body, ['error' => 1])) : response()->json(['format_version' => self::FORMAT_VERSION, 'data' => $body], $status);
    }
}
