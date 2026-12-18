<?php

namespace App\Http\Controllers\Console;

use App\Models\AccessRule;
use App\Models\AuditEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

/**
 * Who-sees-what (intent/32 decision 33): held in the DMZ so a change
 * applies the same way in every console. Any console may read the rules;
 * only a console allowed to manage access may change them, on behalf of
 * one of its admin-level users ("changed_by"). The one thing a console
 * writes to the DMZ: never student data.
 */
class AccessController extends ConsoleController
{
    public function index(Request $request)
    {
        return $this->ok(['data' => AccessRule::orderBy('user')->get()->map(fn ($r) => ReadController::rule($r))->all()]);
    }

    public function update(Request $request, string $user)
    {
        $console = $request->attributes->get('dmz_console');
        if (! $console->manages_access) {
            return $this->error('access_not_managed', 403);
        }
        $check = Validator::make(['user' => $user] + $request->all(), [
            'user' => ['required', 'email', 'max:255'],
            'format_version' => ['required', 'in:'.self::FORMAT_VERSION],
            'companies' => ['present', 'nullable', 'array', 'max:500'],
            'companies.*' => ['string', 'max:64', 'distinct'],
            'see_questions' => ['required_without:level', 'boolean'],
            // User 2026-12-10: one of the Sun's levels; the level's console tasks then decide the switches.
            'level' => ['sometimes', 'nullable', 'string', 'exists:levels,code'],
            // Round 3 decision 74: whether this user reviews reports (until DaVinci levels).
            'see_reports' => ['sometimes', 'boolean'],
            // Round 5 decision 83: whether this user may write invitations (the console must be allowed too).
            'invitations' => ['sometimes', 'boolean'],
            // Round 6: whether this user may issue and revoke seats, and link companies (the console must be allowed too).
            'seats' => ['sometimes', 'boolean'],
            'links' => ['sometimes', 'boolean'],
            // Round 10: whether this user may keep range hubs (the console must be allowed too).
            'hubs' => ['sometimes', 'boolean'],
            // Round 11: whether this user may revoke enrollments and switch students off and on (the console must be allowed too).
            'students' => ['sometimes', 'boolean'],
            'changed_by' => ['required', 'email', 'max:255'],
        ]);
        if ($check->fails()) {
            return $this->error('invalid', 422, ['errors' => $check->errors()->toArray()]);
        }
        $data = $check->validated();
        $before = AccessRule::where('user', mb_strtolower($user))->first();
        $rule = AccessRule::updateOrCreate(['user' => mb_strtolower($user)], [
            'companies' => $data['companies'] === null ? null : array_values($data['companies']),
            'level' => array_key_exists('level', $data) ? $data['level'] : $before?->level,
            'see_questions' => (bool) ($data['see_questions'] ?? $before?->see_questions ?? false),
            'see_reports' => (bool) ($data['see_reports'] ?? $before?->see_reports ?? false),
            'invitations' => (bool) ($data['invitations'] ?? $before?->invitations ?? false),
            'seats' => (bool) ($data['seats'] ?? $before?->seats ?? false),
            'links' => (bool) ($data['links'] ?? $before?->links ?? false),
            'hubs' => (bool) ($data['hubs'] ?? $before?->hubs ?? false),
            'students' => (bool) ($data['students'] ?? $before?->students ?? false),
            'updated_by_console_id' => $console->id,
            'updated_by_user' => mb_strtolower($data['changed_by']),
        ]);
        AuditEntry::record('access_rule_saved', "user {$rule->user}", [
            'before' => $before ? ['level' => $before->level, 'companies' => $before->companies, 'see_questions' => $before->see_questions, 'see_reports' => $before->see_reports, 'invitations' => $before->invitations, 'seats' => $before->seats, 'links' => $before->links, 'hubs' => $before->hubs, 'students' => $before->students] : null,
            'after' => ['level' => $rule->level, 'companies' => $rule->companies, 'see_questions' => $rule->see_questions, 'see_reports' => $rule->see_reports, 'invitations' => $rule->invitations, 'seats' => $rule->seats, 'links' => $rule->links, 'hubs' => $rule->hubs, 'students' => $rule->students],
        ], "console {$console->name} for {$rule->updated_by_user}");

        return $this->ok(['data' => ReadController::rule($rule)]);
    }

    public function destroy(Request $request, string $user)
    {
        $console = $request->attributes->get('dmz_console');
        if (! $console->manages_access) {
            return $this->error('access_not_managed', 403);
        }
        $changedBy = (string) $request->query('changed_by');
        if (! filter_var($changedBy, FILTER_VALIDATE_EMAIL)) {
            return $this->error('invalid', 422, ['errors' => ['changed_by' => ['Name the admin-level user making the change.']]]);
        }
        $rule = AccessRule::where('user', mb_strtolower($user))->first();
        if (! $rule) {
            return $this->error('not_found', 404);
        }
        $rule->delete();
        AuditEntry::record('access_rule_removed', "user {$rule->user}", ['companies' => $rule->companies, 'see_questions' => $rule->see_questions], "console {$console->name} for ".mb_strtolower($changedBy));

        return $this->ok(['removed' => $rule->user]);
    }
}
