<?php

namespace App\Http\Controllers\Provision;

use App\Models\AuditEntry;
use App\Models\Instructor;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

/**
 * Instructor accounts from the governance suite's Kiosk dashboard (user
 * 2026-12-29). The suite says who the instructors are, and it is the only
 * place they sign in: it then asks for their field session
 * (POST /v1/field/session/delegated). Instructors have no password or
 * authenticator on the DMZ and get no setup link.
 */
class InstructorController
{
    private const REF = '[A-Za-z0-9._:-]{1,80}';

    public function index(): JsonResponse
    {
        return response()->json(['format_version' => '1', 'instructors' => Instructor::orderBy('name')->get()->map(fn (Instructor $i) => $this->show($i))->all()]);
    }

    /** Create or update by the suite's id. A new account answers 201. */
    public function upsert(Request $request, string $ref): JsonResponse
    {
        $data = $request->validate([
            'name' => ['required', 'string', 'max:120'],
            'email' => ['required', 'email', 'max:255'],
            'type' => ['required', Rule::in(Instructor::TYPES)],
            'psb_licence' => ['nullable', 'string', 'max:40'],
            'ltc_licence' => ['nullable', 'string', 'max:40'],
            'status' => ['sometimes', Rule::in(['active', 'suspended'])],
        ]);
        $email = Str::lower(trim($data['email']));
        $i = Instructor::where('external_ref', $ref)->first();
        $byEmail = Instructor::where('email', $email)->first();
        if ($byEmail && $i && $byEmail->id !== $i->id) {
            return $this->conflict('Another instructor already has that email.');
        }
        if (! $i && $byEmail) {
            if ($byEmail->external_ref !== null) {
                return $this->conflict('That email belongs to an instructor linked to another id.');
            }
            $i = $byEmail; // an account made here before the suite managed it: link it
        }
        $fields = ['name' => $data['name'], 'email' => $email, 'type' => $data['type'],
            'licence_no' => $data['psb_licence'] ?? null, 'ltc_licence_no' => $data['ltc_licence'] ?? null];
        $created = ! $i;
        if ($created) {
            $i = Instructor::create($fields + ['external_ref' => $ref, 'source' => 'governance']);
        } else {
            $i->forceFill($fields + ['external_ref' => $ref, 'source' => 'governance'])->save();
        }
        $changed = $created ? array_keys($fields) : array_keys($i->getChanges());
        if (isset($data['status']) && $data['status'] !== $i->status) {
            $this->setStatus($i, $data['status']);
            $changed[] = 'status';
        }
        $changed = array_values(array_diff($changed, ['updated_at']));
        $body = ['format_version' => '1', 'created' => $created, 'instructor' => $this->show($i)];
        if ($created) {
            AuditEntry::record('instructor_added', "instructor {$i->uid}", ['type' => $i->type, 'licence_no' => $i->licence_no, 'ltc_licence_no' => $i->ltc_licence_no, 'external_ref' => $ref], 'provisioning');
        } elseif ($changed) {
            AuditEntry::record('instructor_updated', "instructor {$i->uid}", ['fields' => $changed, 'external_ref' => $ref], 'provisioning');
        }

        return response()->json($body, $created ? 201 : 200);
    }

    public static function refPattern(): string
    {
        return self::REF;
    }

    private function setStatus(Instructor $i, string $status): void
    {
        $i->forceFill(['status' => $status])->save();
        if ($status === 'suspended') {
            $i->sessions()->whereNull('ended_at')->update(['ended_at' => now()]);
        }
        AuditEntry::record($status === 'active' ? 'instructor_restore' : 'instructor_suspend', "instructor {$i->uid}", [], 'provisioning');
    }

    private function show(Instructor $i): array
    {
        return ['id' => $i->uid, 'ref' => $i->external_ref, 'name' => $i->name, 'email' => $i->email, 'type' => $i->type,
            'psb_licence' => $i->licence_no, 'ltc_licence' => $i->ltc_licence_no, 'status' => $i->status,
            'last_signed_in_at' => $i->last_signed_in_at?->toIso8601ZuluString()];
    }

    private function conflict(string $message): JsonResponse
    {
        return response()->json(['format_version' => '1', 'error' => 'conflict', 'message' => $message], 409);
    }
}
