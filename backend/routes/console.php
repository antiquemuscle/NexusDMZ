<?php

use Illuminate\Support\Str;
use Illuminate\Support\Facades\Password;
use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\Console;
use App\Models\ConsoleKey;
use App\Models\ConsoleScope;
use App\Models\Event;
use App\Models\FeedItem;
use App\Models\Person;
use App\Services\Feed;
use App\Models\School;
use App\Models\SchoolKey;
use App\Models\User;
use App\Services\Keys;
use App\Services\Purge;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Artisan;

/*
 * Setup commands (round 1): what the admin pages do, for scripts and for
 * the first admin. Each change is written to the DMZ's audit log.
 */
Artisan::command('dmz:school:add {uid : the school ID from NexusLMS School Settings} {name}', function (string $uid, string $name) {
    if (! preg_match('/^[0-9a-z]{26}$/', $uid)) {
        $this->error('A school ID is 26 lower-case letters and digits (NexusLMS School Settings).');

        return 1;
    }
    $school = School::firstOrCreate(['uid' => $uid], ['name' => $name]);
    AuditEntry::record($school->wasRecentlyCreated ? 'school_added' : 'school_seen', "school {$uid}", ['name' => $name]);
    $this->info(($school->wasRecentlyCreated ? 'Added ' : 'Already here: ')."{$school->name} ({$uid})");
})->purpose('Connect a NexusLMS school to this DMZ');

Artisan::command('dmz:key:issue {uid} {--label=}', function (string $uid, Keys $keys) {
    $school = School::where('uid', $uid)->firstOrFail();
    $issued = $keys->issue($school, $this->option('label'));
    $this->info("Key for {$school->name}. The secret is shown ONCE: put it in NexusLMS School Settings → DMZ.");
    $this->line('  key id: '.$issued['key']->key_id);
    $this->line('  secret: '.$issued['secret']);
})->purpose('Issue a school key (the secret is shown once)');

Artisan::command('dmz:key:revoke {key_id}', function (string $keyId, Keys $keys) {
    $keys->revoke(SchoolKey::where('key_id', $keyId)->firstOrFail());
    $this->info("Revoked {$keyId}.");
})->purpose('Revoke a school key');

Artisan::command('dmz:company:add {company_id} {name}', function (string $companyId, string $name) {
    if (! preg_match('/^[A-Za-z0-9._-]{1,64}$/', $companyId)) {
        $this->error('A company ID uses letters, digits, dots, dashes and underscores (as in NexusLMS groups).');

        return 1;
    }
    $company = Company::updateOrCreate(['company_id' => $companyId], ['name' => $name]);
    AuditEntry::record('company_saved', "company {$companyId}", ['name' => $name]);
    $this->info("Saved {$company->company_id}: {$company->name}");
})->purpose('Add or rename a company');

Artisan::command('dmz:admin:add {email} {name} {--role=manager}', function (string $email, string $name) {
    $role = (string) $this->option('role');
    if (! in_array($role, User::ROLES, true)) {
        $this->error('Role is manager or auditor.');

        return 1;
    }
    $password = $this->secret('Password (12+ characters)');
    if (strlen((string) $password) < 12) {
        $this->error('Use at least 12 characters.');

        return 1;
    }
    $user = User::updateOrCreate(['email' => strtolower($email)], ['name' => $name, 'password' => Hash::make($password), 'role' => $role]);
    AuditEntry::record('admin_saved', "admin {$user->email}", ['role' => $role]);
    $this->info("Admin {$user->email} can sign in at /admin.");
})->purpose('Add an admin for the DMZ admin pages');

Artisan::command('dmz:admin:invite {email} {name} {--role=}', function (string $email, string $name) {
    // --role=auditor: a read-only admin (auditors, regulators): every page and report, no changes.
    // Without --role a new admin is a manager and a re-invited one keeps their role.
    $role = $this->option('role');
    if ($role !== null && ! in_array($role, User::ROLES, true)) {
        $this->error('Role is manager or auditor.');

        return 1;
    }
    // Nobody types a password for someone else: the admin chooses it from a one-use link (7 days).
    // The DMZ sends no email, so the link is printed for the operator to pass on privately.
    $email = strtolower(trim($email));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL)) {
        $this->error('That isn\'t an email address.');

        return 1;
    }
    $user = User::firstOrNew(['email' => $email]);
    $user->name = $name;
    $user->role = $role ?? ($user->role ?: 'manager');
    if (! $user->exists) {
        $user->password = Hash::make(Str::password(40)); // never told to anyone
    }
    $user->save();
    $token = Password::broker()->createToken($user);
    AuditEntry::record('admin_invited', "admin {$user->email}", ['role' => $user->role]);
    $this->line(rtrim((string) config('app.url'), '/').'/admin/set-password/'.$token.'?email='.urlencode($user->email));
})->purpose('Add an admin (or re-invite one) and print a one-use set-password link, good for 7 days');

Artisan::command('dmz:purge {dmz_id} {--reason=}', function (string $dmzId, Purge $purge) {
    $reason = trim((string) $this->option('reason'));
    if ($reason === '') {
        $this->error('A reason is required (--reason="…"): it is kept in the audit log.');

        return 1;
    }
    $counts = $purge->person($dmzId, $reason);
    $this->info("Purged {$dmzId}: ".json_encode($counts));
})->purpose('Remove a person and everything about them (decision 27)');

/*
 * Consoles (docs/api/console.md): add one, give it keys, and say what it may
 * have. The admin pages (Consoles) do the same.
 */
Artisan::command('dmz:console:add {name} {--manages-access : may change who-sees-what for its users}', function (string $name) {
    $console = Console::firstOrCreate(['name' => $name], ['manages_access' => (bool) $this->option('manages-access')]);
    if (! $console->wasRecentlyCreated && $this->option('manages-access') && ! $console->manages_access) {
        $console->update(['manages_access' => true]);
    }
    AuditEntry::record($console->wasRecentlyCreated ? 'console_added' : 'console_seen', "console {$console->name}", ['manages_access' => $console->manages_access]);
    $this->info(($console->wasRecentlyCreated ? 'Added' : 'Already here:')." console {$console->name} (id {$console->id}). It sees nothing until it has a scope: dmz:console:scope.");
})->purpose('Add a management console');

Artisan::command('dmz:console:key:issue {console : name or id} {--label=}', function (string $console, Keys $keys) {
    $c = Console::where('name', $console)->orWhere('id', ctype_digit($console) ? (int) $console : 0)->firstOrFail();
    $issued = $keys->issueConsole($c, $this->option('label'));
    $this->info("Key for {$c->name}. The secret is shown ONCE: give it to the console's administrator.");
    $this->line('  key id: '.$issued['key']->key_id);
    $this->line('  secret: '.$issued['secret']);
})->purpose('Issue a console key (the secret is shown once)');

Artisan::command('dmz:console:key:revoke {key_id}', function (string $keyId, Keys $keys) {
    $keys->revokeConsole(ConsoleKey::where('key_id', $keyId)->firstOrFail());
    $this->info("Revoked {$keyId}.");
})->purpose('Revoke a console key');

Artisan::command('dmz:console:scope {console : name or id} {--school= : a school ID (uid); none = every school} {--company= : a company ID; none = every company and every independent student} {--questions : may read question content}', function (string $console) {
    $c = Console::where('name', $console)->orWhere('id', ctype_digit($console) ? (int) $console : 0)->firstOrFail();
    $school = $this->option('school') ? School::where('uid', $this->option('school'))->firstOrFail() : null;
    $scope = ConsoleScope::create(['console_id' => $c->id, 'school_id' => $school?->id, 'company_id' => $this->option('company') ?: null, 'see_questions' => (bool) $this->option('questions')]);
    AuditEntry::record('console_scope_added', "console {$c->name}", ['scope' => $scope->id, 'school' => $school?->uid, 'company_id' => $scope->company_id, 'see_questions' => $scope->see_questions]);
    $this->info("{$c->name} may now have: ".($school ? $school->name : 'every school').', '.($scope->company_id ? "company {$scope->company_id} (and independents who gave it permission)" : 'every company and independent student').($scope->see_questions ? ', with question content' : '').". Scope id {$scope->id}.");
})->purpose('Let a console have a school and company (or all of them)');

Artisan::command('dmz:console:scope:remove {scope_id}', function (int $scopeId) {
    $scope = ConsoleScope::with('school')->findOrFail($scopeId);
    $console = Console::find($scope->console_id);
    $scope->delete();
    AuditEntry::record('console_scope_removed', "console {$console->name}", ['scope' => $scopeId, 'school' => $scope->school?->uid, 'company_id' => $scope->company_id]);
    $this->info("Removed scope {$scopeId} from {$console->name}.");
})->purpose('Remove one of a console\'s scopes');

Artisan::command('dmz:feed:backfill', function (Feed $feed) {
    if (FeedItem::exists()) {
        $this->error('The feed already has rows. Backfill is for a DMZ that held data before the feed existed.');

        return 1;
    }
    $students = 0;
    Person::with('schoolStudents')->orderBy('id')->each(function (Person $p) use ($feed, &$students) {
        $feed->student($p, $p->schoolStudents->first()?->school_id ?? \App\Models\School::value('id'));
        $students++;
    });
    $events = 0;
    Event::whereNotNull('projected_at')->orderBy('occurred_at')->orderBy('id')->each(function (Event $e) use ($feed, &$events) {
        $feed->event($e);
        $events++;
    });
    $this->info("Feed filled: {$students} students, {$events} events.");
})->purpose('Fill the console feed from data received before it existed');
