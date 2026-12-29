<?php

use App\Models\AuditEntry;
use App\Models\Company;
use App\Models\CompanyLink;
use App\Models\Console;
use App\Models\ConsoleKey;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\Event;
use App\Models\FeedItem;
use App\Models\FieldClientKey;
use App\Models\FieldLocation;
use App\Models\FieldSession;
use App\Models\Group;
use App\Models\Hub;
use App\Models\Instructor;
use App\Models\Level;
use App\Models\Person;
use App\Models\Platform;
use App\Models\PlatformKey;
use App\Models\ProvisioningKey;
use App\Models\Satellite;
use App\Models\School;
use App\Models\SchoolKey;
use App\Models\Setting;
use App\Models\SunKey;
use App\Models\User;
use App\Services\BacklogAlerts;
use App\Services\CompanyLinks;
use App\Services\ConsoleCertificateFields;
use App\Services\Enroll\OrderReviews;
use App\Services\Feed;
use App\Services\Field\Claims;
use App\Services\Field\Dispatch;
use App\Services\Hubs;
use App\Services\Keys;
use App\Services\Purge;
use App\Services\Relay\Heartbeat;
use App\Services\Relay\SunPush;
use App\Services\Seats;
use App\Support\DmzKind;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Str;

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

Artisan::command('dmz:key:revoke {key_id}', function (string $key_id, Keys $keys) {
    $keyId = $key_id;
    $keys->revoke(SchoolKey::where('key_id', $keyId)->firstOrFail());
    $this->info("Revoked {$keyId}.");
})->purpose('Revoke a school key');

Artisan::command('dmz:company:add {company_id} {name}', function (string $company_id, string $name) {
    $companyId = $company_id;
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
    $level = $role === 'auditor' ? 'C-L2' : 'EXEC'; // admin levels (user, 2026-12-10); change with dmz:admin:level
    $user = User::updateOrCreate(['email' => strtolower($email)], ['name' => $name, 'password' => Hash::make($password), 'role' => $role, 'level' => $level]);
    AuditEntry::record('admin_saved', "admin {$user->email}", ['level' => $level]);
    $this->info("Admin {$user->email} can sign in at /admin.");
})->purpose('Add an admin for the DMZ admin pages');

Artisan::command('dmz:level:list', function () {
    $this->table(['Code', 'Name', 'Who', 'Domain', 'Read-only', 'Tasks'], Level::orderBy('rank')->get()->map(fn (Level $l) => [$l->code, $l->name, $l->persona, $l->domain, $l->read_only ? 'yes' : '', implode(' ', $l->tasks)]));
    $this->table(['Admin', 'Level'], User::orderBy('email')->get()->map(fn (User $u) => [$u->email, $u->level ?? 'none']));
})->purpose('The admin levels (seven tiers, set on the Sun) and each admin\'s level here');

Artisan::command('dmz:admin:level {email} {level}', function (string $email, string $level) {
    abort_unless((bool) Level::byCode($level), 1, 'Not a level.');
    $user = User::where('email', strtolower($email))->firstOrFail();
    $before = $user->level;
    $user->update(['level' => $level]);
    AuditEntry::record('admin_level_changed', "admin {$user->email}", ['before' => $before, 'after' => $level]);
    $this->info("{$user->email}: {$level}.");
})->purpose('Set an admin\'s level on this DMZ');

Artisan::command('dmz:admin:invite {email} {name} {--level= : one of the levels (dmz:level:list); a new admin without one is EXEC} {--role= : old form: manager = EXEC, auditor = C-L2}', function (string $email, string $name) {
    // Admin levels (user, 2026-12-10): a re-invited admin keeps their level unless one is given.
    $role = $this->option('role');
    if ($role !== null && ! in_array($role, User::ROLES, true)) {
        $this->error('Role is manager or auditor (or use --level).');

        return 1;
    }
    $level = $this->option('level') ?? ($role === null ? null : ($role === 'auditor' ? 'C-L2' : 'EXEC'));
    if ($level !== null && ! Level::byCode($level)) {
        $this->error('Not a level: '.Level::orderBy('rank')->pluck('code')->implode(', '));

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
    $user->level = $level ?? ($user->level ?: 'EXEC');
    $user->role = Level::byCode($user->level)?->read_only ? 'auditor' : 'manager'; // the old column, kept in step
    if (! $user->exists) {
        $user->password = Hash::make(Str::password(40)); // never told to anyone
    }
    $user->save();
    $token = Password::broker()->createToken($user);
    AuditEntry::record('admin_invited', "admin {$user->email}", ['level' => $user->level]);
    $this->line(rtrim((string) config('app.url'), '/').'/admin/set-password/'.$token.'?email='.urlencode($user->email));
})->purpose('Add an admin (or re-invite one) and print a one-use set-password link, good for 7 days');

Artisan::command('dmz:purge {dmz_id} {--reason=}', function (string $dmz_id, Purge $purge) {
    $dmzId = $dmz_id;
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

Artisan::command('dmz:console:key:revoke {key_id}', function (string $key_id, Keys $keys) {
    $keyId = $key_id;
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

Artisan::command('dmz:console:scope:remove {scope_id}', function (int $scope_id) {
    $scopeId = $scope_id;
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
        $feed->student($p, $p->schoolStudents->first()?->school_id ?? School::value('id'));
        $students++;
    });
    $events = 0;
    Event::whereNotNull('projected_at')->orderBy('occurred_at')->orderBy('id')->each(function (Event $e) use ($feed, &$events) {
        $feed->event($e);
        $events++;
    });
    $this->info("Feed filled: {$students} students, {$events} events.");
})->purpose('Fill the console feed from data received before it existed');

/*
 * The planetary model, first slice (intent/32 decisions 39-51). On a
 * satellite: issue the key its Sun signs with. On the Sun: add the
 * satellite with that key; the scheduler pushes every minute.
 */
Artisan::command('dmz:sun:key:issue {--label=}', function () {
    $secret = Str::random(48);
    $key = SunKey::create(['key_id' => 'sun_'.strtolower(Str::random(24)), 'secret' => Crypt::encryptString($secret), 'label' => $this->option('label')]);
    AuditEntry::record('sun_key_issued', 'sun', ['key_id' => $key->key_id, 'label' => $key->label]);
    $this->line("key_id: {$key->key_id}");
    $this->line("secret: {$secret}");
    $this->comment('Shown once. Give both to the Sun: dmz:satellite:add <name> <this DMZ\'s URL> <key_id> (secret on standard input).');
})->purpose('On a satellite: issue the key its Sun DMZ signs pushes with');

Artisan::command('dmz:sun:key:revoke {key_id}', function (string $key_id) {
    $keyId = $key_id;
    SunKey::where('key_id', $keyId)->whereNull('revoked_at')->firstOrFail()->update(['revoked_at' => now()]);
    AuditEntry::record('sun_key_revoked', 'sun', ['key_id' => $keyId]);
    $this->info('Revoked.');
})->purpose('On a satellite: revoke a Sun key');

Artisan::command('dmz:satellite:add {name} {url} {key_id} {--school=* : a school ID (uid) it receives; none = every school} {--instructor : an instructor DMZ (receives practical enrollments only)}', function (string $name, string $url, string $key_id) {
    $keyId = $key_id;
    $secret = stream_isatty(STDIN) ? (string) $this->secret('Secret the satellite issued') : trim((string) stream_get_contents(STDIN));
    if (strlen($secret) < 32) {
        $this->error('No secret given (type it, or send it on standard input).');

        return 1;
    }
    $schools = $this->option('school') ?: null;
    $kind = $this->option('instructor') ? 'instructor' : 'satellite';
    $satellite = Satellite::updateOrCreate(['name' => $name], ['url' => rtrim($url, '/'), 'key_id' => $keyId, 'secret' => Crypt::encryptString($secret), 'school_uids' => $schools, 'kind' => $kind]);
    AuditEntry::record('satellite_added', "satellite {$name}", ['url' => $satellite->url, 'key_id' => $keyId, 'schools' => $schools ?? 'every school', 'kind' => $kind]);
    $this->info("Satellite {$name} saved. It receives ".($schools ? implode(', ', $schools) : 'every school').'.');
})->purpose('On the Sun: add (or update) a satellite DMZ to push to');

Artisan::command('dmz:satellite:schools {name} {--school=*} {--all : every school}', function (string $name) {
    $satellite = Satellite::where('name', $name)->firstOrFail();
    $schools = $this->option('all') ? null : ($this->option('school') ?: null);
    if (! $this->option('all') && $schools === null) {
        $this->error('Give --school=<uid> (one or more) or --all.');

        return 1;
    }
    $satellite->update(['school_uids' => $schools]);
    AuditEntry::record('satellite_schools', "satellite {$name}", ['schools' => $schools ?? 'every school']);
    $this->info('Saved. Data already sent stays on the satellite; schools added now are sent from here on.');
})->purpose('On the Sun: which schools a satellite receives');

Artisan::command('dmz:satellite:status {name} {status : active or paused}', function (string $name, string $status) {
    abort_unless(in_array($status, ['active', 'paused'], true), 1, 'active or paused');
    Satellite::where('name', $name)->firstOrFail()->update(['status' => $status]);
    AuditEntry::record('satellite_status', "satellite {$name}", ['status' => $status]);
    $this->info("{$name}: {$status}.");
})->purpose('On the Sun: pause or resume pushing to a satellite');

Artisan::command('dmz:satellite:push {name? : one satellite; none = every active one that is due} {--due : only satellites whose push interval has passed}', function (SunPush $push, ?string $name = null) {
    $satellites = Satellite::when($name, fn ($q) => $q->where('name', $name), fn ($q) => $q->where('status', 'active'))->orderBy('id')->get();
    $failed = 0;
    foreach ($satellites as $s) {
        // Each satellite's own push interval (round 3 decision 77).
        if ($this->option('due') && $s->last_push_at && $s->last_push_at->gt(now()->subSeconds(max(15, (int) $s->push_seconds) - 2))) {
            continue;
        }
        $r = $push->push($s);
        if ($r['error']) {
            $failed++;
            $this->error("{$s->name}: {$r['error']}");
        } elseif ($name || $r['sent'] > 0) {
            $this->info("{$s->name}: {$r['sent']} sent.");
        }
    }

    return $failed ? 1 : 0;
})->purpose('On the Sun: push what is new to the satellites (the scheduler runs this every minute)');

Artisan::command('dmz:satellite:list', function (SunPush $push) {
    $rows = Satellite::orderBy('id')->get()->map(function (Satellite $s) use ($push) {
        $b = $push->backlog($s);

        return [$s->name.($s->kind === 'instructor' ? ' (instructor DMZ)' : ''), $s->url, $s->status, $s->school_uids ? implode(' ', $s->school_uids) : 'every school', $s->kind === 'instructor' ? "{$b['practical']} practical" : "{$b['feed']} / {$b['questions']}", $s->last_ok_at?->toDateTimeString() ?? '-',
            ($s->heartbeat_at?->toDateTimeString() ?? '-')." (missed {$s->missed_beats} in a row; {$s->beats_ok} ok / {$s->beats_missed} missed)", $s->last_error ? mb_substr($s->last_error, 0, 60) : ''];
    });
    $this->table(['Name', 'URL', 'Status', 'Schools', 'To send (feed / questions)', 'Last good push', 'Last heartbeat', 'Last error'], $rows);
})->purpose('On the Sun: the satellites and how far each has got');

/*
 * Round 3 setup commands: enrollment platforms on a satellite (stage 2),
 * cycle and company settings for satellites (decisions 77, stage 9), the
 * never-change field keys on the Sun (decision 72). Each change is audited.
 */
Artisan::command('dmz:platform:add {name} {schools* : the school IDs its keys may enroll into}', function (string $name, array $schools) {
    $unknown = array_diff($schools, School::whereIn('uid', $schools)->pluck('uid')->all());
    if ($unknown) {
        $this->error('Not schools on this DMZ: '.implode(', ', $unknown));

        return 1;
    }
    $platform = Platform::updateOrCreate(['name' => $name], ['school_uids' => array_values(array_unique($schools))]);
    AuditEntry::record('platform_saved', "platform {$name}", ['schools' => $platform->school_uids]);
    $this->info("Platform {$name}: may enroll into ".count($platform->school_uids).' school(s). Issue a key with dmz:platform:key.');
})->purpose('On a satellite: add an enrollment platform (or change its schools)');

Artisan::command('dmz:platform:key {name} {--label=}', function (string $name) {
    $platform = Platform::where('name', $name)->first();
    if (! $platform) {
        $this->error("No platform named {$name}.");

        return 1;
    }
    [$key, $token] = PlatformKey::issue($platform, $this->option('label'));
    AuditEntry::record('platform_key_issued', "platform {$name}", ['prefix' => $key->prefix]);
    $this->info("Key {$key->prefix} for {$name}. The token, shown this once (send it privately):");
    $this->line($token);
})->purpose('On a satellite: issue a Bearer key for a platform (the token is shown once)');

Artisan::command('dmz:platform:revoke {prefix}', function (string $prefix) {
    $key = PlatformKey::where('prefix', $prefix)->first();
    if (! $key) {
        $this->error("No key {$prefix}.");

        return 1;
    }
    $key->update(['revoked_at' => now()]);
    AuditEntry::record('platform_key_revoked', "platform {$key->platform->name}", ['prefix' => $prefix]);
    $this->info("Revoked {$prefix}.");
})->purpose('On a satellite: revoke a platform key');

Artisan::command('dmz:platform:status {name} {status : active or suspended}', function (string $name, string $status) {
    if (! in_array($status, ['active', 'suspended'], true)) {
        $this->error('Status is active or suspended.');

        return 1;
    }
    $n = Platform::where('name', $name)->update(['status' => $status]);
    AuditEntry::record('platform_status', "platform {$name}", ['status' => $status]);
    $this->info($n ? "{$name}: {$status}." : "No platform named {$name}.");
})->purpose('On a satellite: suspend or reactivate a platform');

Artisan::command('dmz:platform:list', function () {
    $schools = School::pluck('name', 'uid');
    $this->table(['Platform', 'Status', 'Schools', 'Live keys', 'Requests'], Platform::withCount(['keys as live' => fn ($q) => $q->whereNull('revoked_at')])->orderBy('name')->get()
        ->map(fn ($p) => [$p->name, $p->status, collect($p->school_uids)->map(fn ($u) => $schools[$u] ?? $u)->implode(', '), $p->live, EnrollmentRequest::where('platform_id', $p->id)->count()]));
})->purpose('On a satellite: the enrollment platforms');

Artisan::command('dmz:satellite:cycle {name} {seconds : how often the Sun pushes to it (15 or more)}', function (string $name, string $seconds) {
    if (! ctype_digit($seconds) || (int) $seconds < 15) {
        $this->error('Seconds: a whole number, 15 or more.');

        return 1;
    }
    $n = Satellite::where('name', $name)->update(['push_seconds' => (int) $seconds]);
    AuditEntry::record('satellite_cycle', "satellite {$name}", ['push_seconds' => (int) $seconds]);
    $this->info($n ? "{$name}: pushed every {$seconds} seconds." : "No satellite named {$name}.");
})->purpose('On the Sun: how often a satellite is pushed to (decision 77)');

Artisan::command('dmz:satellite:companies {name} {companies* : company IDs, or "all"}', function (string $name, array $companies) {
    $value = $companies === ['all'] ? null : array_values(array_unique($companies));
    $n = Satellite::where('name', $name)->update(['company_ids' => $value === null ? null : json_encode($value)]);
    AuditEntry::record('satellite_companies', "satellite {$name}", ['companies' => $value]);
    $this->info($n ? "{$name}: ".($value === null ? 'every company' : 'only '.implode(', ', $value)).'. Students already sent stay until purged.' : "No satellite named {$name}.");
})->purpose('On the Sun: limit a satellite to companies (round 3 stage 9)');

Artisan::command('dmz:satellite:codes {name} {codes* : 3-letter company codes, or "none"}', function (string $name, array $codes) {
    $value = null;
    if ($codes !== ['none']) {
        $value = [];
        foreach ($codes as $c) {
            $code = Hubs::code($c);
            if (! $code || $code === Hub::RETAIL) {
                $this->error("{$c} is not a company code (3 letters; RETAIL is every satellite's already).");

                return 1;
            }
            $value[] = $code;
        }
        $value = array_values(array_unique($value));
    }
    $s = Satellite::where('name', $name)->where('kind', 'satellite')->first();
    if (! $s) {
        $this->error("No satellite named {$name}.");

        return 1;
    }
    $s->update(['company_codes' => $value]);
    AuditEntry::record('satellite_codes', "satellite {$name}", ['company_codes' => $value]);
    $this->info($value === null
        ? "{$name} is designated to no code: it gets every student, and its consoles keep no hub list."
        : "{$name} is designated to ".implode(', ', $value).': it gets their students and every RETAIL student, and its consoles keep those hub lists. Students already sent stay until purged.');
})->purpose('On the Sun: designate a satellite to company codes (round 10, decisions 127, 138)');

Artisan::command('dmz:never-change {keys?* : profile field keys; none = show the list} {--clear}', function (array $keys = []) {
    if ($this->option('clear')) {
        $keys = [];
    } elseif ($keys === []) {
        $list = (array) Setting::get(Setting::NEVER_CHANGE, []);
        $this->info($list ? 'Never-change fields: '.implode(', ', $list) : 'No never-change fields set.');

        return 0;
    }
    Setting::put(Setting::NEVER_CHANGE, array_values(array_unique($keys)));
    AuditEntry::record('never_change_set', 'setting never_change_keys', ['keys' => $keys]);
    $this->info($keys ? 'Never-change fields: '.implode(', ', $keys) : 'Never-change fields cleared.');
})->purpose('On the Sun: the profile field keys that never change (decision 72)');

// Backlog alerts (user, 2026-12-09): an offline hop with something waiting; day 3 alert, day 7 critical, daily reminders until answered.
Artisan::command('dmz:alerts:check', function (BacklogAlerts $alerts) {
    $r = $alerts->check();
    $this->info("Backlog events: {$r['watching']} watched, {$r['sent']} message(s) sent, {$r['archived']} archived.");
})->purpose('Check for backlog events (offline hops with something waiting) and send alerts');
Schedule::command('dmz:alerts:check')->hourly()->withoutOverlapping();

// Heartbeat (user, 2026-12-10): every 15 seconds the Sun pings each active satellite and counts the
// beats; alerts follow the thresholds set on the Sun (missed beats in a row), checked after each beat.
Artisan::command('dmz:heartbeat', function (Heartbeat $heartbeat, BacklogAlerts $alerts) {
    $beat = $heartbeat->beat();
    if ($beat !== []) {
        $alerts->check();
    }
    foreach ($beat as $name => $ok) {
        $this->line(($ok ? 'answered  ' : 'MISSED    ').$name);
    }
})->purpose('On the Sun: one heartbeat to every active satellite, then check alerts');
Schedule::command('dmz:heartbeat')->everyFifteenSeconds()->withoutOverlapping();

Artisan::command('dmz:heartbeat:thresholds {--warning= : missed beats in a row before an alert} {--critical= : missed beats in a row before a critical alert} {--satellite= : one satellite (none = the Sun\'s own, for every satellite)} {--clear : the satellite goes back to the Sun\'s thresholds}', function () {
    $sat = $this->option('satellite') ? Satellite::where('name', $this->option('satellite'))->firstOrFail() : null;
    if ($sat && $this->option('clear')) {
        $sat->update(['heartbeat_warning' => null, 'heartbeat_critical' => null]);
        AuditEntry::record('heartbeat_thresholds', "satellite {$sat->name}", ['cleared' => true]);
    } elseif ($this->option('warning') !== null || $this->option('critical') !== null) {
        $now = $sat ? Heartbeat::thresholdsFor($sat) : Heartbeat::thresholds();
        Heartbeat::setThresholds((int) ($this->option('warning') ?? $now['warning']), (int) ($this->option('critical') ?? $now['critical']), $sat);
    }
    $t = $sat ? Heartbeat::thresholdsFor($sat->fresh()) : Heartbeat::thresholds();
    $s = Heartbeat::SECONDS;
    $this->info(($sat ? $sat->name : 'Every satellite').": alert after {$t['warning']} missed beats in a row (".($t['warning'] * $s)." s), critical after {$t['critical']} (".($t['critical'] * $s).' s).');
})->purpose('On the Sun: show or set how many missed heartbeats are allowed');

// Practical claims past their expiry are released and NexusLMS told (class_done), user 2026-12-26.
Schedule::call(fn () => app(Claims::class)->expire())->everyFifteenMinutes()->name('field-claims:expire')->withoutOverlapping();
// Certificate fields (2026-12-26): deleted five minutes after they arrive if the console never read them.
Schedule::call(fn () => ConsoleCertificateFields::expire())->everyMinute()->name('certificate-fields:expire')->withoutOverlapping();

// Every 15 seconds; each satellite is pushed when its own interval has passed (decision 77).
Schedule::command('dmz:satellite:push --due')->everyFifteenSeconds()->withoutOverlapping();

// Round 5 (intent/32 decisions 83, 94): company links at the Sun, and which consoles may write invitations.
Artisan::command('dmz:group:company {school : school ID (uid)} {lms_group_id} {company : a company ID, or "none"} {--reason=}', function (string $school, int $lms_group_id, string $company, CompanyLinks $links) {
    $s = School::where('uid', $school)->firstOrFail();
    $group = Group::where('school_id', $s->id)->where('lms_group_id', $lms_group_id)->first();
    if (! $group) {
        $this->error("No group {$lms_group_id} from {$s->name} yet (it arrives with NexusLMS's group events).");

        return 1;
    }
    // Round 6: kept as a company link, like a console's (decision 106).
    if ($company === 'none') {
        $active = CompanyLink::where('kind', 'group')->where('status', 'active')->where('school_id', $s->id)->where('lms_group_id', $lms_group_id)->get();
        foreach ($active as $link) {
            $links->remove($link, 'DMZ manager', $this->option('reason') ?: 'Removed by the DMZ manager');
        }
        $this->info($active->isEmpty() ? 'No company link to remove.' : "{$group->name}: link removed; the group has NexusLMS's company again.");

        return 0;
    }
    [$link] = $links->write('group', $s, $lms_group_id, null, $company, 'DMZ manager', null, $this->option('reason'));
    $this->info("{$group->name} at {$s->name}: company {$company} ({$link->uid}). Satellites hear on their next push.");
})->purpose('On the Sun: link a NexusLMS group to a company (round 5 decision 94, round 6 decision 106)');

Artisan::command('dmz:console:seats {console : name or id} {--off}', function (string $console) {
    $c = Console::where('name', $console)->orWhere('id', ctype_digit($console) ? (int) $console : 0)->firstOrFail();
    $c->update(['seats' => ! $this->option('off')]);
    AuditEntry::record('console_seats', "console {$c->name}", ['seats' => $c->seats]);
    $this->info($c->seats ? "{$c->name} may issue and revoke seats, for its users whose access rule allows seats." : "{$c->name} may no longer issue seats.");
})->purpose('Let a console issue and revoke seats (round 6, decisions 83-84, 109)');

Artisan::command('dmz:console:links {console : name or id} {--off}', function (string $console) {
    $c = Console::where('name', $console)->orWhere('id', ctype_digit($console) ? (int) $console : 0)->firstOrFail();
    $c->update(['links' => ! $this->option('off')]);
    AuditEntry::record('console_links', "console {$c->name}", ['links' => $c->links]);
    $this->info($c->links ? "{$c->name} may link companies to students and groups, for its users whose access rule allows links." : "{$c->name} may no longer link companies.");
})->purpose('Let a console link companies to students and groups (round 6, decision 106)');

Artisan::command('dmz:console:students {console : name or id} {--off}', function (string $console) {
    $c = Console::where('name', $console)->orWhere('id', ctype_digit($console) ? (int) $console : 0)->firstOrFail();
    $c->update(['students' => ! $this->option('off')]);
    AuditEntry::record('console_students', "console {$c->name}", ['students' => $c->students]);
    $this->info($c->students
        ? "{$c->name} may revoke enrollments and switch students off and on, for its users whose access rule allows students."
        : "{$c->name} may no longer revoke enrollments or switch students.");
})->purpose('Let a console revoke enrollments and switch students off and on (round 11, NexusLMS intent/32 decisions 141-150)');

Artisan::command('dmz:console:hubs {console : name or id} {--off}', function (string $console) {
    $c = Console::where('name', $console)->orWhere('id', ctype_digit($console) ? (int) $console : 0)->firstOrFail();
    $c->update(['hubs' => ! $this->option('off')]);
    AuditEntry::record('console_hubs', "console {$c->name}", ['hubs' => $c->hubs]);
    $this->info($c->hubs
        ? "{$c->name} may keep the range hubs of this satellite's company codes, for its users whose access rule allows hubs."
        : "{$c->name} may no longer keep range hubs.");
})->purpose('Let a console keep range hubs (round 10, decision 138)');

Artisan::command('dmz:hub:add {code : 3 letters, or RETAIL} {facility} {town} {--kind=local : local or remote} {--address=} {--msa=} {--by=the DMZ administrator}', function (string $code, string $facility, string $town) {
    // Round 10: enter a list at the Sun (e.g. RETAIL, or a company's first list for testing). Same rules as Admin → Range hubs.
    if (! Seats::isSun()) {
        $this->error("On a satellite, the company's console keeps its list.");

        return 1;
    }
    $code = Hubs::code($code);
    $kind = (string) $this->option('kind');
    if (! $code || ! in_array($kind, Hub::KINDS, true) || mb_strlen(trim($facility)) < 2 || mb_strlen(trim($town)) < 2) {
        $this->error('A code is 3 letters or RETAIL; kind is local or remote; facility and town are at least 2 characters.');

        return 1;
    }
    if (Hubs::nameTaken($code, $facility, $town)) {
        $this->line("Already on the {$code} list: {$facility}, {$town}.");

        return 0;
    }
    $hub = app(Hubs::class)->create($code, ['name' => $facility, 'town' => $town, 'kind' => $kind, 'address' => $this->option('address'), 'msa_reference' => $this->option('msa')], (string) $this->option('by'));
    $this->info("{$hub->uid}  {$code}  {$hub->name}, {$hub->town} ({$hub->kind})");
})->purpose('Add a range hub to a list at the Sun (round 10)');

Artisan::command('dmz:console:invites {console : name or id} {--off}', function (string $console) {
    $c = Console::where('name', $console)->orWhere('id', ctype_digit($console) ? (int) $console : 0)->firstOrFail();
    $c->update(['invites' => ! $this->option('off')]);
    AuditEntry::record('console_invites', "console {$c->name}", ['invites' => $c->invites]);
    $this->info($c->invites
        ? "{$c->name} may write invitations, for its users whose access rule allows them (the console sets that)."
        : "{$c->name} may no longer write invitations.");
})->purpose('Let a console write invitations (round 5, decision 83)');

/*
 * The instructor DMZ (intent/36, stage 1): field instructors and client keys.
 * Its admin pages do the same (Instructors, Clients).
 */
Artisan::command('dmz:instructor:add {email} {name} {--licence= : PSB instructor licence number} {--ltc= : LTC instructor licence number} {--external : a subcontractor (default: AeA internal)}', function (string $email, string $name) {
    if (! DmzKind::isInstructor()) {
        $this->error('This is not the instructor DMZ (DMZ_KIND=instructor).');

        return 1;
    }
    $email = strtolower(trim($email));
    if (! filter_var($email, FILTER_VALIDATE_EMAIL) || Instructor::where('email', $email)->exists()) {
        $this->error('Not an email address, or an instructor already has it.');

        return 1;
    }
    $i = Instructor::create(['email' => $email, 'name' => $name, 'licence_no' => $this->option('licence'), 'ltc_licence_no' => $this->option('ltc'), 'type' => $this->option('external') ? 'external' : 'internal']);
    $link = $i->issueSetupLink();
    AuditEntry::record('instructor_added', "instructor {$i->uid}", ['type' => $i->type, 'licence_no' => $i->licence_no]);
    $this->line("{$i->uid} added. One-use setup link (7 days), pass it on privately:");
    $this->line($link);
})->purpose('Instructor DMZ: add a field instructor and print their one-use setup link');

Artisan::command('dmz:instructor:link {email}', function (string $email) {
    $i = Instructor::where('email', strtolower(trim($email)))->first();
    if (! $i) {
        $this->error('No instructor has that email.');

        return 1;
    }
    $link = $i->issueSetupLink();
    AuditEntry::record('instructor_setup_link', "instructor {$i->uid}", ['note' => 'password and authenticator reset']);
    $this->line($link);
})->purpose('Instructor DMZ: a new setup link (resets the password and authenticator, signs them out)');

Artisan::command('dmz:instructor:status {email} {status : active or suspended}', function (string $email, string $status) {
    $i = Instructor::where('email', strtolower(trim($email)))->first();
    if (! $i || ! in_array($status, ['active', 'suspended'], true)) {
        $this->error('No instructor has that email, or the status is not active or suspended.');

        return 1;
    }
    $i->forceFill(['status' => $status])->save();
    if ($status === 'suspended') {
        $i->sessions()->whereNull('ended_at')->update(['ended_at' => now()]);
    }
    AuditEntry::record($status === 'active' ? 'instructor_restore' : 'instructor_suspend', "instructor {$i->uid}");
    $this->info("{$i->name} is {$status}.");
})->purpose('Instructor DMZ: suspend or restore an instructor');

Artisan::command('dmz:instructor:unlock {email}', function (string $email) {
    $i = Instructor::where('email', strtolower(trim($email)))->first();
    if (! $i) {
        $this->error('No instructor has that email.');

        return 1;
    }
    $i->forceFill(['failed_attempts' => 0, 'locked_until' => null, 'lookup_locked_at' => null])->save();
    AuditEntry::record('instructor_unlock', "instructor {$i->uid}");
    $this->info("{$i->name} is unlocked.");
})->purpose('Instructor DMZ: unlock an instructor after too many wrong sign-ins');

Artisan::command('dmz:instructor:list', function () {
    $this->table(['ID', 'Name', 'Email', 'PSB', 'LTC', 'Type', 'Status', 'Set up', 'Last sign-in'], Instructor::orderBy('name')->get()->map(fn ($i) => [
        $i->uid, $i->name, $i->email, $i->licence_no, $i->ltc_licence_no, $i->type, $i->status.($i->isLocked() ? ' (locked)' : ''), $i->hasAuthenticator() ? 'yes' : 'no', $i->last_signed_in_at?->toDateTimeString() ?? 'never',
    ]));
})->purpose('Instructor DMZ: list field instructors');

Artisan::command('dmz:field:key {kind : aea_kiosk, web_portal or phone} {--label=}', function (string $kind) {
    if (! array_key_exists($kind, FieldClientKey::KINDS)) {
        $this->error('Kind is one of: '.implode(', ', array_keys(FieldClientKey::KINDS)));

        return 1;
    }
    [$key, $token] = FieldClientKey::issue($kind, $this->option('label'));
    AuditEntry::record('field_client_key_issued', "client key {$key->prefix}", ['kind' => $kind, 'label' => $key->label]);
    $this->line($token);
})->purpose('Instructor DMZ: issue a client key for a field app (printed once)');

Artisan::command('dmz:field:revoke {prefix}', function (string $prefix) {
    $key = FieldClientKey::where('prefix', $prefix)->first();
    if (! $key) {
        $this->error('No client key has that prefix.');

        return 1;
    }
    $key->forceFill(['revoked_at' => now()])->save();
    FieldSession::where('field_client_key_id', $key->id)->whereNull('ended_at')->update(['ended_at' => now()]);
    AuditEntry::record('field_client_key_revoked', "client key {$key->prefix}", ['kind' => $key->kind]);
    $this->info("{$prefix} revoked.");
})->purpose('Instructor DMZ: revoke a field app client key');

Artisan::command('dmz:instructor:ltc {email} {licence? : LTC instructor licence; leave out to clear}', function (string $email, ?string $licence = null) {
    $i = Instructor::where('email', strtolower(trim($email)))->first();
    if (! $i) {
        $this->error('No instructor has that email.');

        return 1;
    }
    $i->forceFill(['ltc_licence_no' => $licence !== null && trim($licence) !== '' ? trim($licence) : null])->save();
    AuditEntry::record('instructor_updated', "instructor {$i->uid}", ['fields' => ['ltc_licence_no'], 'ltc_licence_no' => $i->ltc_licence_no]);
    $this->info("{$i->name}: LTC licence ".($i->ltc_licence_no ?? 'cleared').'.');
})->purpose('Instructor DMZ: set or clear an instructor\'s LTC instructor licence');

Artisan::command('dmz:provision:key {--label=}', function () {
    if (! DmzKind::isInstructor()) {
        $this->error('This is not the instructor DMZ (DMZ_KIND=instructor).');

        return 1;
    }
    [$key, $token] = ProvisioningKey::issue($this->option('label'));
    AuditEntry::record('provisioning_key_issued', "provisioning key {$key->prefix}", ['label' => $key->label]);
    $this->line($token);
})->purpose('Instructor DMZ: issue the governance suite\'s provisioning key (printed once)');

Artisan::command('dmz:provision:revoke {prefix}', function (string $prefix) {
    $key = ProvisioningKey::where('prefix', $prefix)->first();
    if (! $key) {
        $this->error('No provisioning key has that prefix.');

        return 1;
    }
    $key->forceFill(['revoked_at' => now()])->save();
    AuditEntry::record('provisioning_key_revoked', "provisioning key {$key->prefix}");
    $this->info("{$prefix} revoked.");
})->purpose('Instructor DMZ: revoke a provisioning key');

Artisan::command('dmz:field:keys', function () {
    $this->table(['Prefix', 'Kind', 'Label', 'Last used', 'Revoked'], FieldClientKey::latest()->get()->map(fn ($k) => [$k->prefix, $k->kind, $k->label, $k->last_used_at?->toDateTimeString() ?? 'never', $k->revoked_at?->toDateTimeString() ?? '']));
})->purpose('Instructor DMZ: list field app client keys');

/* Instructor DMZ stage 4: dispatch. */
Artisan::command('dmz:location:add {name}', function (string $name) {
    if (FieldLocation::byName($name)) {
        $this->error('That location is already on the list.');

        return 1;
    }
    FieldLocation::create(['name' => trim($name)]);
    AuditEntry::record('location_added', 'location '.trim($name));
    $this->info('Added.');
})->purpose('Instructor DMZ: add a practical location (same name as in NexusLMS School Settings)');

Artisan::command('dmz:instructor:locations {email} {locations* : location names}', function (string $email, array $locations) {
    $i = Instructor::where('email', strtolower(trim($email)))->first();
    $found = collect($locations)->map(fn ($n) => FieldLocation::byName($n));
    if (! $i || $found->contains(null)) {
        $this->error('No instructor has that email, or a location is not on the list.');

        return 1;
    }
    $i->locations()->sync($found->pluck('id')->all());
    AuditEntry::record('instructor_locations', "instructor {$i->uid}", ['locations' => $found->pluck('name')->all()]);
    $this->info("{$i->name}: ".$found->pluck('name')->implode(', '));
})->purpose('Instructor DMZ: set the locations an instructor works (replaces their list)');

Artisan::command('dmz:dispatch:group', function (Dispatch $dispatch) {
    $r = $dispatch->group('console command');
    $this->info($r['offers'].' proposed '.($r['offers'] === 1 ? 'class' : 'classes').' for '.$r['students'].' '.($r['students'] === 1 ? 'student' : 'students').'.');
    if ($r['no_location']) {
        $this->warn('Not placed (no known location): '.implode(', ', $r['no_location']));
    }
})->purpose('Instructor DMZ: group waiting students into proposed classes (replaces unclaimed proposals)');

Artisan::command('dmz:review-alerts {addresses?* : email addresses; none shows the list} {--off : email no one}', function (array $addresses) {
    if ($this->option('off')) {
        Setting::put(OrderReviews::ALERT_TO, []);
        AuditEntry::record('review_alerts_set', 'review alerts', ['to' => []]);
        $this->info('Review alerts are off.');

        return 0;
    }
    if ($addresses === []) {
        $to = (array) Setting::get(OrderReviews::ALERT_TO, []);
        $this->info($to === [] ? 'Review alerts are off.' : 'Review alerts go to: '.implode(', ', $to));

        return 0;
    }
    $to = array_values(array_unique(array_map(fn ($a) => mb_strtolower(trim($a)), $addresses)));
    foreach ($to as $a) {
        if (! filter_var($a, FILTER_VALIDATE_EMAIL)) {
            $this->error("Not an email address: {$a}");

            return 1;
        }
    }
    Setting::put(OrderReviews::ALERT_TO, $to);
    AuditEntry::record('review_alerts_set', 'review alerts', ['to' => $to]);
    $this->info('Review alerts go to: '.implode(', ', $to).(Seats::isSatellite() ? ' (this is a satellite: only the Sun emails)' : ''));
})->purpose('Order review: who the Sun emails when order lines go to review (optional; off by default)');

Artisan::command('dmz:reviews:backfill {--days=30} {--dry-run}', function (OrderReviews $reviews) {
    $r = $reviews->backfill(max(1, (int) $this->option('days')), (bool) $this->option('dry-run'));
    $this->info(($this->option('dry-run') ? 'Would open ' : 'Opened ').$r['opened'].' review(s) for lines refused before order review'
        .($this->option('dry-run') ? '.' : "; {$r['superseded']} closed at once (sent again since)."));
})->purpose('Order review: open reviews for platform lines refused before it existed');
