<?php

use App\Models\AuditEntry;
use App\Models\Company;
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

Artisan::command('dmz:admin:add {email} {name}', function (string $email, string $name) {
    $password = $this->secret('Password (12+ characters)');
    if (strlen((string) $password) < 12) {
        $this->error('Use at least 12 characters.');

        return 1;
    }
    $user = User::updateOrCreate(['email' => strtolower($email)], ['name' => $name, 'password' => Hash::make($password)]);
    AuditEntry::record('admin_saved', "admin {$user->email}");
    $this->info("Admin {$user->email} can sign in at /admin.");
})->purpose('Add an admin for the DMZ admin pages');

Artisan::command('dmz:purge {dmz_id} {--reason=}', function (string $dmzId, Purge $purge) {
    $reason = trim((string) $this->option('reason'));
    if ($reason === '') {
        $this->error('A reason is required (--reason="…"): it is kept in the audit log.');

        return 1;
    }
    $counts = $purge->person($dmzId, $reason);
    $this->info("Purged {$dmzId}: ".json_encode($counts));
})->purpose('Remove a person and everything about them (decision 27)');
