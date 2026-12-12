<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\Level;
use App\Models\SunKey;
use App\Models\User;
use App\Services\Keys;
use App\Services\Relay\Heartbeat;
use App\Support\Signature;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;

/** Admin levels (user, 2026-12-10): seven tiers on the Sun, aligned with the LEXaiNOVA consoles. */
class LevelsTest extends IntakeTestCase
{
    private function admin(string $level, string $email): User
    {
        return User::create(['name' => $level, 'email' => $email, 'password' => bcrypt('a long test password'), 'level' => $level]);
    }

    public function test_eight_tiers_in_order_with_exec_and_ops_split(): void
    {
        // The eighth, Field Instructor, came with the instructor DMZ (intent/36, 2026-12-12).
        $this->assertSame(['C-L1', 'C-L2', 'C-L3', 'C-L4', 'AUX-INST', 'FIELD', 'OPS', 'EXEC'], Level::orderBy('rank')->pluck('code')->all());
        $this->assertSame('change', Level::byCode('EXEC')->mode('sun.levels'));
        $this->assertSame('none', Level::byCode('OPS')->mode('sun.levels'));
        $this->assertSame('change', Level::byCode('OPS')->mode('sun.students'), 'purge became Change on Students');
        $this->assertSame('see', Level::byCode('C-L2')->mode('sun.students'));
        $this->assertTrue(Level::byCode('C-L2')->read_only);
    }

    public function test_pages_follow_the_admins_level(): void
    {
        $this->actingAs($this->admin('OPS', 'ops@example.test'));
        $this->get('/admin/schools')->assertOk();
        $this->get('/admin/satellites')->assertOk();
        $this->get('/admin/levels')->assertForbidden();
        $this->get('/admin')->assertOk()->assertDontSee('>Levels<', false);

        $this->flushSession();
        $this->actingAs($this->admin('C-L3', 'groups@example.test'));
        $this->get('/admin')->assertForbidden(); // a client tier works in its console, not on the DMZ
        $this->get('/admin/people')->assertForbidden();
        $this->get('/admin/password')->assertOk();

        $this->flushSession();
        $this->actingAs($this->admin('C-L2', 'regulator@example.test'));
        $this->get('/admin/audit')->assertOk();
        $this->post('/admin/schools', ['uid' => '01abcdefghjkmnpqrstvwxyz09', 'name' => 'X'])->assertForbidden();
    }

    /** The whole dashboard as it was loaded, with some changes. */
    private function form(array $changes = []): array
    {
        $levels = [];
        foreach (Level::orderBy('rank')->get() as $l) {
            $levels[$l->code] = ['name' => $l->name, 'persona' => $l->persona, 'scope' => $l->scope, 'domain' => $l->domain,
                'areas' => collect(Level::AREAS)->keys()->mapWithKeys(fn ($a) => [$a => $l->mode($a)])->all(),
                'console' => array_values(array_intersect($l->tasks, array_keys(Level::CONSOLE)))];
        }

        return array_replace_recursive(['levels' => $levels, 'warning' => 20, 'critical' => 240], $changes);
    }

    public function test_the_dmz_admin_sets_what_each_level_sees_and_changes_from_the_dashboard(): void
    {
        $exec = $this->admin('EXEC', 'exec@example.test');
        $ops = $this->admin('OPS', 'ops@example.test');
        $this->actingAs($exec);
        $this->get('/admin/levels')->assertOk()->assertSee('Corporate Sponsor')->assertSee('What each level can see and change')->assertSee('Heartbeat');

        // OPS may see schools but no longer change them; C-L3's console tasks change.
        $seq = Level::byCode('OPS')->seq;
        $form = $this->form(['levels' => ['OPS' => ['areas' => ['sun.schools' => 'see']], 'C-L3' => ['console' => ['console.seats', 'console.links']]], 'admins' => [$ops->id => 'OPS']]);
        $form['levels']['C-L3']['console'] = ['console.seats', 'console.links'];
        $this->post('/admin/levels', $form)->assertRedirect()->assertSessionHas('status');
        $this->assertSame('see', Level::byCode('OPS')->mode('sun.schools'));
        $this->assertGreaterThan($seq, Level::byCode('OPS')->seq, 'pushed to satellites with the next push');
        $this->assertSame(['console.seats', 'console.links'], Level::byCode('C-L3')->tasks);
        $this->assertSame(2, AuditEntry::where('action', 'level_changed')->count(), 'only the levels that changed');

        $this->flushSession();
        $this->actingAs($ops);
        $this->get('/admin/schools')->assertOk()->assertDontSee('Connect a school');
        $this->post('/admin/schools', ['uid' => '01abcdefghjkmnpqrstvwxyz09', 'name' => 'X'])->assertForbidden();
        $this->get('/admin/levels')->assertForbidden();

        // Nobody locks the dashboard away from themselves, or changes their own level.
        $this->flushSession();
        $this->actingAs($exec);
        $this->post('/admin/levels', $this->form(['levels' => ['EXEC' => ['areas' => ['sun.levels' => 'see']]]]))->assertSessionHasErrors('levels');
        $this->post('/admin/levels', $this->form(['admins' => [$exec->id => 'OPS', $ops->id => 'C-L2']]))->assertRedirect();
        $this->assertSame(['EXEC', 'C-L2'], [$exec->fresh()->level, $ops->fresh()->level]);

        // Heartbeat thresholds on the same dashboard.
        $this->post('/admin/levels', $this->form(['warning' => 8, 'critical' => 4]))->assertSessionHasErrors('critical');
        $this->post('/admin/levels', $this->form(['warning' => 8, 'critical' => 120]))->assertRedirect();
        $this->assertSame(['warning' => 8, 'critical' => 120], Heartbeat::thresholds());

        $this->post('/admin/levels/add', ['code' => 'C-L5', 'name' => 'Client Tier 5', 'domain' => 'CLIENT'])->assertRedirect();
        $this->assertSame([], Level::byCode('C-L5')->tasks);

        // On a satellite the levels are the Sun's: shown, not changed; admins' levels are still set here.
        SunKey::create(['key_id' => 'sunk_test', 'secret' => Crypt::encryptString(str_repeat('k', 48))]);
        $this->get('/admin/levels')->assertOk()->assertDontSee('name="levels[C-L4][name]"', false)->assertDontSee('id="heartbeat"', false);
        $this->post('/admin/levels', $this->form(['levels' => ['C-L3' => ['console' => []]], 'admins' => [$ops->id => 'C-L1']]))->assertRedirect();
        $this->assertSame(['console.seats', 'console.links'], Level::byCode('C-L3')->tasks, 'unchanged on a satellite');
        $this->assertSame('C-L1', $ops->fresh()->level);
        $l3 = Level::byCode('C-L3');
        Level::fromSun(Level::state($l3->fill(['tasks' => ['console.reports']])));
        $this->assertSame(['console.reports'], Level::byCode('C-L3')->tasks);
    }

    public function test_a_console_access_rule_naming_a_level_follows_its_tasks(): void
    {
        $console = Console::create(['name' => 'LEXaiNOVA', 'manages_access' => true, 'invites' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $key = [$issued['key']->key_id, $issued['secret']];
        $call = function (string $method, string $uri, array $body = []) use ($key): TestResponse {
            $json = $method === 'GET' ? '' : json_encode($body);
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach (Signature::headers($key[0], $key[1], $method, $uri, $json) as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
            }

            return $this->call($method, $uri, [], [], [], $server, $json);
        };

        $call('PUT', '/v1/console/access/manager@acme.example', ['format_version' => '1', 'companies' => ['ACME'], 'level' => 'C-L3', 'links' => true, 'changed_by' => 'admin@lex.example'])
            ->assertOk()->assertJsonPath('data.level', 'C-L3')->assertJsonPath('data.seats', true)->assertJsonPath('data.links', false)
            ->assertJsonPath('data.see_questions', false)->assertJsonPath('data.invitations', true);
        $rule = AccessRule::where('user', 'manager@acme.example')->sole();
        $this->assertTrue($rule->allows('console.seats'));
        $this->assertFalse($rule->allows('console.links'), 'the level decides, not the switch');

        $call('PUT', '/v1/console/access/x@acme.example', ['format_version' => '1', 'companies' => null, 'level' => 'NOPE', 'changed_by' => 'admin@lex.example'])->assertStatus(422);
        // Without a level the switches still work as before.
        $call('PUT', '/v1/console/access/old@acme.example', ['format_version' => '1', 'companies' => null, 'see_questions' => true, 'changed_by' => 'admin@lex.example'])
            ->assertOk()->assertJsonPath('data.level', null)->assertJsonPath('data.see_questions', true)->assertJsonPath('data.seats', false);
    }
}
