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

    public function test_seven_tiers_in_order_with_exec_and_ops_split(): void
    {
        $this->assertSame(['C-L1', 'C-L2', 'C-L3', 'C-L4', 'AUX-INST', 'OPS', 'EXEC'], Level::orderBy('rank')->pluck('code')->all());
        $this->assertTrue(Level::byCode('EXEC')->allows('sun.levels'));
        $this->assertFalse(Level::byCode('OPS')->allows('sun.levels'));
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

    public function test_the_sun_sets_levels_and_admins_and_every_change_is_audited(): void
    {
        $exec = $this->admin('EXEC', 'exec@example.test');
        $ops = $this->admin('OPS', 'ops@example.test');
        $this->actingAs($exec);
        $this->get('/admin/levels')->assertOk()->assertSee('Corporate Sponsor')->assertSee('Save C-L4');

        $seq = Level::byCode('C-L3')->seq;
        $this->post('/admin/levels/C-L3', ['name' => 'Client Tier 3', 'persona' => 'Group Manager', 'domain' => 'CLIENT', 'scope' => 'Assigned groups',
            'read_only' => 0, 'tasks' => ['console.seats', 'console.links']])->assertRedirect();
        $l3 = Level::byCode('C-L3');
        $this->assertSame(['console.seats', 'console.links'], $l3->tasks);
        $this->assertGreaterThan($seq, $l3->seq, 'pushed to satellites with the next push');
        $this->assertTrue(AuditEntry::where('action', 'level_changed')->where('subject', 'level C-L3')->exists());

        // Nobody locks themselves out, or changes their own level.
        $this->post('/admin/levels/EXEC', ['name' => 'Executive Director', 'domain' => 'EXEC_OPS', 'tasks' => ['sun.overview']])->assertSessionHasErrors('tasks');
        $this->post("/admin/levels-admins/{$exec->id}", ['level' => 'OPS'])->assertSessionHasErrors('level');
        $this->post("/admin/levels-admins/{$ops->id}", ['level' => 'C-L2'])->assertRedirect();
        $this->assertSame('C-L2', $ops->fresh()->level);

        $this->post('/admin/levels', ['code' => 'C-L5', 'name' => 'Client Tier 5', 'domain' => 'CLIENT'])->assertRedirect();
        $this->assertSame([], Level::byCode('C-L5')->tasks);

        // On a satellite the levels are the Sun's: shown, not edited; the Sun's copy arrives with the push.
        SunKey::create(['key_id' => 'sunk_test', 'secret' => Crypt::encryptString(str_repeat('k', 48))]);
        $this->get('/admin/levels')->assertOk()->assertDontSee('Save C-L4');
        $this->post('/admin/levels/C-L3', ['name' => 'X', 'domain' => 'CLIENT', 'tasks' => []])->assertForbidden();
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
