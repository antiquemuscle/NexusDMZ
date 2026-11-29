<?php

namespace App\Http\Controllers\Admin;

use App\Models\AccessRule;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Console;
use App\Models\ConsoleKey;
use App\Models\ConsoleScope;
use App\Models\School;
use App\Services\Keys;
use Illuminate\Http\Request;

/** Consoles (docs/api/console.md): add one, its keys, what it may have, and the who-sees-what rules consoles have set. */
class ConsoleController
{
    public function index()
    {
        $consoles = Console::withCount(['scopes', 'keys as live_keys' => fn ($q) => $q->whereNull('revoked_at')])->orderBy('name')->get();
        $rules = AccessRule::orderBy('user')->get();

        return view('admin.consoles', compact('consoles', 'rules'));
    }

    public function store(Request $request)
    {
        $data = $request->validate(['name' => ['required', 'string', 'max:255', 'unique:consoles,name']]);
        $console = Console::create($data + ['manages_access' => $request->boolean('manages_access')]);
        AuditEntry::record('console_added', "console {$console->name}", ['manages_access' => $console->manages_access]);

        return redirect()->route('admin.consoles.show', $console)->with('status', "{$console->name} is added. Give it a scope and a key.");
    }

    public function show(Console $console)
    {
        $keys = $console->keys()->orderByDesc('id')->get();
        $scopes = $console->scopes()->with('school')->orderBy('id')->get();
        $schools = School::orderBy('name')->get();
        $companies = Company::orderBy('name')->get();

        return view('admin.console', compact('console', 'keys', 'scopes', 'schools', 'companies'));
    }

    public function update(Request $request, Console $console)
    {
        $data = $request->validate(['status' => ['required', 'in:active,suspended']]);
        $console->update(['status' => $data['status'], 'manages_access' => $request->boolean('manages_access')]);
        AuditEntry::record('console_saved', "console {$console->name}", ['status' => $console->status, 'manages_access' => $console->manages_access]);

        return back()->with('status', 'Saved.');
    }

    public function issueKey(Request $request, Console $console, Keys $keys)
    {
        $label = $request->validate(['label' => ['nullable', 'string', 'max:100']])['label'] ?? null;
        try {
            $issued = $keys->issueConsole($console, $label);
        } catch (\RuntimeException $e) {
            return back()->withErrors(['key' => $e->getMessage()]);
        }

        return back()->with('new_key', ['key_id' => $issued['key']->key_id, 'secret' => $issued['secret']]);
    }

    public function revokeKey(Console $console, ConsoleKey $key, Keys $keys)
    {
        abort_unless($key->console_id === $console->id, 404);
        $keys->revokeConsole($key);

        return back()->with('status', "Key {$key->key_id} revoked.");
    }

    public function addScope(Request $request, Console $console)
    {
        $data = $request->validate([
            'school_id' => ['nullable', 'integer', 'exists:schools,id'],
            'company_id' => ['nullable', 'string', 'max:64'],
        ]);
        $scope = $console->scopes()->create([
            'school_id' => $data['school_id'] ?? null,
            'company_id' => ($data['company_id'] ?? '') ?: null,
            'see_questions' => $request->boolean('see_questions'),
        ]);
        AuditEntry::record('console_scope_added', "console {$console->name}", ['scope' => $scope->id, 'school_id' => $scope->school_id, 'company_id' => $scope->company_id, 'see_questions' => $scope->see_questions]);

        return back()->with('status', 'Scope added.');
    }

    public function removeScope(Console $console, ConsoleScope $scope)
    {
        abort_unless($scope->console_id === $console->id, 404);
        $scope->delete();
        AuditEntry::record('console_scope_removed', "console {$console->name}", ['scope' => $scope->id, 'school_id' => $scope->school_id, 'company_id' => $scope->company_id]);

        return back()->with('status', 'Scope removed.');
    }
}
