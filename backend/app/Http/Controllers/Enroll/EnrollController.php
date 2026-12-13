<?php

namespace App\Http\Controllers\Enroll;

use App\Models\EnrollmentRequest;
use App\Models\PlatformKey;
use App\Models\School;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\EnrollmentIntake;
use App\Services\Enroll\Invitations;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/** The enrollment API on a satellite (round 3 stage 2; nexusdmz docs/api/enrollments.md, format 1). */
class EnrollController
{
    private function key(Request $request): PlatformKey
    {
        return $request->attributes->get('dmz_platform_key');
    }

    public function ping(Request $request)
    {
        $platform = $this->key($request)->platform;
        $schools = School::whereIn('uid', $platform->school_uids ?? [])->orderBy('name')->get();

        return response()->json(['format_version' => '1', 'ok' => true, 'platform' => $platform->name,
            'schools' => $schools->map(fn ($s) => ['school_id' => $s->uid, 'name' => $s->name])->all()]);
    }

    public function catalog(Request $request, Catalogs $catalogs)
    {
        return response()->json($catalogs->forPlatform($this->key($request)->platform));
    }

    public function store(Request $request, EnrollmentIntake $intake)
    {
        $v = Validator::make($request->all(), [
            'format_version' => ['required', 'in:1'],
            'order_id' => ['required', 'string', 'max:120'],
            'idempotency_key' => ['required', 'string', 'max:120'],
            'source' => ['nullable', 'string', 'max:40'],
            'invitation_id' => ['nullable', 'string', 'max:120'],
            'purchaser' => ['nullable', 'array'],
            'purchaser.name' => ['nullable', 'string', 'max:255'],
            'purchaser.email' => ['nullable', 'email', 'max:255'],
            'line_items' => ['required', 'array', 'min:1', 'max:200'],
            'line_items.*.school_id' => ['required', 'string', 'size:26'],
            'line_items.*.type' => ['required', 'in:'.implode(',', EnrollmentIntake::TYPES)],
            // A course by id, or by its routing code and language (AEA-REF-ROUTE-001, 2026-12-13).
            'line_items.*.course_id' => ['nullable', 'integer'],
            'line_items.*.course_code' => ['nullable', 'string', 'max:64'],
            'line_items.*.language' => ['nullable', 'in:en,es'],
            'line_items.*.quantity' => ['required_if:line_items.*.type,group_seats', 'nullable', 'integer', 'min:1', 'max:10000'],
            'line_items.*.extension_days' => ['nullable', 'integer', 'min:1'],
            'line_items.*.email' => ['required', 'email', 'max:255'],
            'line_items.*.first_name' => ['nullable', 'string', 'max:255'],
            'line_items.*.last_name' => ['nullable', 'string', 'max:255'],
            'line_items.*.phone' => ['nullable', 'string', 'max:50'],
            'line_items.*.state' => ['nullable', 'string', 'max:50'],
            'line_items.*.company_id' => ['nullable', 'string', 'max:64', 'regex:/^[A-Za-z0-9._-]+$/'],
            // The EAN (user, 2026-12-10): for the whole order or one line; none = RETAIL.
            'ean' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/'],
            'line_items.*.ean' => ['nullable', 'string', 'max:32', 'regex:/^[A-Za-z0-9._-]+$/'],
            // Round 6 (decision 88): the NexusLMS group whose seat the enrollment takes, and optionally the seat.
            'line_items.*.lms_group_id' => ['nullable', 'integer', 'min:1'],
            'line_items.*.seat_id' => ['nullable', 'string', 'regex:/^seat_[0-9a-z]{26}$/'],
            'line_items.*.profile' => ['nullable', 'array', 'max:100'],
        ]);
        if ($v->fails()) {
            return response()->json(['format_version' => '1', 'error' => 'invalid', 'errors' => $v->errors()], 422);
        }
        [$status, $body] = $intake->accept($this->key($request), $request->all());

        return response()->json(['format_version' => '1'] + $body, $status);
    }

    /** POST /v1/enroll/invitations/verify (round 5): the student holds this invitation. */
    public function verify(Request $request, Invitations $invitations)
    {
        $v = Validator::make($request->all(), [
            'invitation_id' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
        ]);
        if ($v->fails()) {
            return response()->json(['format_version' => '1', 'error' => 'invalid', 'errors' => $v->errors()], 422);
        }
        [$status, $body] = $invitations->verify($this->key($request)->platform, $request->input('invitation_id'), $request->input('email'), $request->input('last_name'));

        return response()->json(['format_version' => '1'] + $body, $status);
    }

    public function show(Request $request, string $idempotencyKey, EnrollmentIntake $intake)
    {
        $r = EnrollmentRequest::where('platform_id', $this->key($request)->platform_id)->where('idempotency_key', $idempotencyKey)->first();
        if (! $r) {
            return response()->json(['format_version' => '1', 'error' => 'not_found'], 404);
        }

        return response()->json(['format_version' => '1'] + $intake->lookup($r));
    }
}
