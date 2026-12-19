<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\GroupSeat;
use App\Models\InboundRequest;
use App\Models\Invitation;
use App\Models\Platform;
use App\Models\PlatformKey;
use App\Models\Satellite;
use App\Models\SunKey;
use App\Models\User;
use App\Services\Enroll\Invitations;
use App\Services\Enroll\SunInbox;
use App\Services\Keys;
use App\Services\Relay\Handup;
use App\Services\Relay\SunPush;
use App\Support\Signature;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Round 5 (intent/32 decisions 92-103): invitations written by a console,
 * checked and used by the onboarding site, handed up to the Sun and pushed
 * to every satellite carrying their schools; NexusLMS groups and their
 * seats at the Sun, with company links made there.
 */
class Round5Test extends IntakeTestCase
{
    private string $token;

    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signed('PUT', '/v1/catalog', ['catalog' => [
            'courses' => [['id' => 2, 'title' => 'Test Course', 'state_course_id' => null], ['id' => 4, 'title' => 'Other Course', 'state_course_id' => null]],
            'packages' => [],
            'fields' => [
                ['key' => 'ssn', 'label' => 'SSN', 'type' => 'text', 'required' => false, 'format' => 'ssn', 'sensitive' => true, 'acknowledgement' => false],
                ['key' => 'dob', 'label' => 'Date of birth', 'type' => 'date', 'required' => false, 'format' => null, 'sensitive' => false, 'acknowledgement' => false],
                ['key' => 'terms', 'label' => 'Terms', 'type' => 'yes_no', 'required' => false, 'sensitive' => false, 'acknowledgement' => true],
            ],
            'groups' => [],
            'unpublished_course_ids' => [3],
            'unpublished_package_ids' => [],
        ]])->assertOk();
        $platform = Platform::create(['name' => 'AeA onboarding', 'school_uids' => [$this->school->uid]]);
        [, $this->token] = PlatformKey::issue($platform, 'test');
        $console = Console::create(['name' => 'LEXaiNOVA', 'manages_access' => true, 'invites' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'viewer@example.test', 'companies' => null, 'see_questions' => false]);
        AccessRule::create(['user' => 'inviter@example.test', 'companies' => null, 'see_questions' => false, 'invitations' => true]);
    }

    /** This DMZ hands up to a Sun (it holds a Sun key). */
    private function asSatellite(): void
    {
        SunKey::create(['key_id' => 'sunk_test', 'secret' => Crypt::encryptString(str_repeat('k', 48))]);
    }

    private function asConsole(string $method, string $uri, array $body = []): TestResponse
    {
        $json = $method === 'GET' ? '' : json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($this->key[0], $this->key[1], $method, $uri, $json) as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call($method, $uri, [], [], [], $server, $json);
    }

    private function enroll(string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)->json($method, $uri, $body);
    }

    private function invitation(array $extra = []): array
    {
        return $extra + [
            'format_version' => '1', 'invitation_id' => 'LNS-2026-TEST-0001', 'company_id' => 'GWFS',
            'email' => 'Test.Student@Example.test', 'first_name' => 'Test', 'last_name' => 'Student',
            'lines' => [['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2]],
            'values' => ['dob' => '1990-01-01'],
        ];
    }

    private function writeInvitation(): void
    {
        $this->asConsole('POST', '/v1/console/invitations?as=inviter@example.test', $this->invitation())->assertCreated();
    }

    public function test_only_an_allowed_console_user_writes_invitations_and_values_are_checked(): void
    {
        $this->asSatellite();
        $this->asConsole('POST', '/v1/console/invitations', $this->invitation())->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->asConsole('POST', '/v1/console/invitations?as=viewer@example.test', $this->invitation())->assertForbidden()->assertJsonPath('error', 'invitations_not_allowed');
        Console::query()->update(['invites' => false]);
        $this->asConsole('POST', '/v1/console/invitations?as=inviter@example.test', $this->invitation())->assertForbidden()->assertJsonPath('error', 'invitations_not_allowed');
        Console::query()->update(['invites' => true]);

        $bad = $this->asConsole('POST', '/v1/console/invitations?as=inviter@example.test', $this->invitation([
            'lines' => [['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 3]],
            'values' => ['ssn' => '900-12-3456', 'terms' => true, 'nope' => 'x'],
        ]))->assertStatus(422)->json('errors');
        $this->assertSame('course_not_published', $bad['lines.0']['code']);
        $this->assertStringContainsString('Sensitive values are never written', $bad['values.ssn']['message']);
        $this->assertStringContainsString('Only the student can confirm', $bad['values.terms']['message']);
        $this->assertArrayHasKey('values.nope', $bad);
        $this->assertSame(0, Invitation::count());

        $data = $this->asConsole('POST', '/v1/console/invitations?as=inviter@example.test', $this->invitation())->assertCreated()->json('data');
        $this->assertSame('waiting', $data['status']);
        $this->assertSame('test.student@example.test', $data['email']);
        // The same again: the same invitation. Different content: refused.
        $this->asConsole('POST', '/v1/console/invitations?as=inviter@example.test', $this->invitation())->assertOk();
        $this->asConsole('POST', '/v1/console/invitations?as=inviter@example.test', $this->invitation(['last_name' => 'Other']))->assertStatus(409);
        $this->assertTrue(Invitation::sole()->pending_handup);

        // Every console in scope reads it (decision 103).
        $this->asConsole('GET', '/v1/console/invitations?as=viewer@example.test')->assertOk()->assertJsonPath('data.0.invitation_id', 'LNS-2026-TEST-0001');
        $this->asConsole('GET', '/v1/console/invitations/LNS-2026-TEST-0001')->assertOk()->assertJsonPath('data.created_by', 'inviter@example.test');
    }

    public function test_onboarding_checks_an_invitation_and_it_locks_after_too_many_failures(): void
    {
        $this->writeInvitation();
        $this->enroll('POST', '/v1/enroll/invitations/verify', ['invitation_id' => 'LNS-2026-TEST-0001', 'email' => 'test.student@example.test', 'last_name' => 'Wrong'])
            ->assertNotFound();
        $ok = $this->enroll('POST', '/v1/enroll/invitations/verify', ['invitation_id' => 'LNS-2026-TEST-0001', 'email' => 'TEST.student@example.test', 'last_name' => 'student'])
            ->assertOk()->json();
        $this->assertSame('opened', $ok['status']);
        $this->assertFalse($ok['student']['returning']);
        $this->assertSame('1990-01-01', $ok['values']['dob']);
        $this->assertArrayNotHasKey('created_by', $ok);

        for ($i = 0; $i < 4; $i++) {
            $this->enroll('POST', '/v1/enroll/invitations/verify', ['invitation_id' => 'LNS-2026-TEST-0001', 'email' => 'x@example.test', 'last_name' => 'Student'])->assertNotFound();
        }
        $this->enroll('POST', '/v1/enroll/invitations/verify', ['invitation_id' => 'LNS-2026-TEST-0001', 'email' => 'test.student@example.test', 'last_name' => 'Student'])
            ->assertStatus(423);
    }

    public function test_a_revoked_invitation_cannot_be_used(): void
    {
        $this->writeInvitation();
        $this->asConsole('POST', '/v1/console/invitations/LNS-2026-TEST-0001/revoke?as=inviter@example.test', ['reason' => ''])->assertStatus(422);
        $this->asConsole('POST', '/v1/console/invitations/LNS-2026-TEST-0001/revoke?as=inviter@example.test', ['reason' => 'Left the company.'])
            ->assertOk()->assertJsonPath('data.status', 'revoked')->assertJsonPath('data.revoked_by', 'inviter@example.test');
        $this->enroll('POST', '/v1/enroll/invitations/verify', ['invitation_id' => 'LNS-2026-TEST-0001', 'email' => 'test.student@example.test', 'last_name' => 'Student'])
            ->assertStatus(410)->assertJsonPath('error', 'revoked');
    }

    /** The whole trip: console → satellite → (onboarding) → Sun → school → Sun → satellite. */
    public function test_an_order_from_an_invitation_goes_up_and_settles_the_invitation(): void
    {
        $this->asSatellite();
        $this->writeInvitation();
        $order = ['format_version' => '1', 'order_id' => 'LNS-2026-TEST-0001', 'idempotency_key' => 'LNS-2026-TEST-0001', 'source' => 'onboarding', 'invitation_id' => 'LNS-2026-TEST-0001', 'line_items' => [
            ['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'email' => 'test.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student', 'company_id' => 'OTHER', 'profile' => ['ssn' => '900-12-3456']],
            ['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 4, 'email' => 'test.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student'],
        ]];
        // 2026-12-19: an invitation that can't be used holds the order's lines for review.
        $this->enroll('POST', '/v1/enroll/orders', ['invitation_id' => 'NOPE', 'idempotency_key' => 'nope-1'] + $order)->assertStatus(202)
            ->assertJsonPath('status', 'held')->assertJsonPath('lines.0.code', 'unknown_invitation');
        EnrollmentRequest::where('idempotency_key', 'nope-1')->delete(); // the rest of this test follows the invited order alone
        $receipt = $this->enroll('POST', '/v1/enroll/orders', $order)->assertStatus(202)->assertJsonPath('lines.1.code', 'not_invited')->json('receipt');
        $request = EnrollmentRequest::where('receipt', $receipt)->sole();
        $this->assertSame('GWFS', $request->lines[0]['company_id'], 'lines take the invitation\'s company');
        $this->assertSame('submitted', Invitation::sole()->status);

        // The hand-up carries the invitation and the order naming it; the Sun takes both.
        $satellite = Satellite::create(['name' => 'testdmz', 'url' => 'https://testdmz.example.test', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        $handup = app(Handup::class)->answer();
        $this->assertSame('LNS-2026-TEST-0001', $handup['enrollments'][0]['invitation_id']);
        $this->assertSame('LNS-2026-TEST-0001', $handup['invitations'][0]['uid']);
        app(Invitations::class)->fromSatellite($satellite, $handup['invitations']);
        app(SunInbox::class)->collect($satellite, $handup['enrollments']);
        $this->assertSame('LNS-2026-TEST-0001', InboundRequest::sole()->invitation_uid);

        // The school enrolls; the Sun settles the invitation and will push it down.
        $item = $this->signed('GET', '/v1/inbox')->assertOk()->json('items.0');
        $this->assertSame('LNS-2026-TEST-0001', $item['invitation_id']);
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'], 'lines' => [
            ['index' => 0, 'status' => 'enrolled', 'lms_user_id' => 77, 'login' => 'new', 'enrollment_ids' => [500]],
        ]]]])->assertOk();
        $inv = Invitation::sole();
        $this->assertSame('partial', $inv->status, 'one line enrolled, one refused at the satellite');
        $this->assertNotNull($inv->seq);
        $this->assertNotNull($receipt);
    }

    public function test_the_sun_pushes_invitations_to_satellites_carrying_their_schools_and_companies(): void
    {
        $this->writeInvitation();
        $satellite = Satellite::create(['name' => 'lonestardmz', 'url' => 'https://sat.example', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        app(Invitations::class)->fromSatellite($satellite, app(Handup::class)->answer()['invitations']);
        $kinds = [];
        Http::fake(function (Request $r) use (&$kinds) {
            foreach (json_decode($r->body(), true)['items'] as $item) {
                $kinds[] = $item['kind'].(isset($item['data']['uid']) ? ':'.$item['data']['uid'] : '');
            }

            return Http::response(['applied' => 1]);
        });
        app(SunPush::class)->push($satellite);
        $this->assertContains('invitation:LNS-2026-TEST-0001', $kinds);

        // A satellite limited to another company never gets it.
        $kinds = [];
        $other = Satellite::create(['name' => 'genericdmz', 'url' => 'https://sat2.example', 'key_id' => 'sun_k2', 'secret' => Crypt::encryptString(str_repeat('s', 48)), 'company_ids' => ['PROSEGUR']]);
        app(SunPush::class)->push($other);
        $this->assertNotContains('invitation:LNS-2026-TEST-0001', $kinds);

        // The origin satellite seeing the Sun's copy clears its hand-up mark.
        app(Invitations::class)->fromSun(Invitations::state(Invitation::sole()));
        $this->assertFalse(Invitation::sole()->pending_handup);
    }

    public function test_group_status_and_seats_arrive_and_a_company_link_made_at_the_sun_stays(): void
    {
        $events = fn (array $list) => $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => $list])->assertOk();
        $events([
            ['id' => 'g1', 'type' => 'group.updated', 'occurred_at' => now()->subMinute()->toIso8601String(), 'payload' => ['lms_group_id' => 1, 'group_name' => 'GardaWorld Federal Services', 'company_id' => null, 'sharing' => 'shared', 'status' => 'active', 'managers' => 1]],
            ['id' => 's1', 'type' => 'group.seats', 'occurred_at' => now()->subMinute()->toIso8601String(), 'payload' => ['lms_group_id' => 1, 'lms_course_id' => 2, 'course_title' => 'Test Course', 'total' => 25, 'used' => 3, 'remaining' => 22]],
        ]);
        $seat = GroupSeat::sole();
        $this->assertSame([25, 3, 22], [$seat->total, $seat->used, $seat->remaining]);

        Artisan::call('dmz:group:company', ['school' => $this->school->uid, 'lms_group_id' => 1, 'company' => 'GWFS']);
        // NexusLMS sends the group again without a company: the Sun's link stays (decision 94).
        $events([['id' => 'g2', 'type' => 'group.updated', 'occurred_at' => now()->toIso8601String(), 'payload' => ['lms_group_id' => 1, 'group_name' => 'GardaWorld', 'company_id' => null, 'status' => 'active']]]);
        $groups = $this->asConsole('GET', '/v1/console/groups')->assertOk()->json('data');
        $this->assertSame('GWFS', $groups[0]['company_id']);
        $this->assertSame('dmz', $groups[0]['company_source']);
        $this->assertSame('GardaWorld', $groups[0]['name']);
        $this->assertSame(22, $groups[0]['seats'][0]['remaining']);
    }

    public function test_the_admin_page_shows_invitations_and_groups(): void
    {
        $this->writeInvitation();
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('correct horse battery')]);
        $this->actingAs($admin)->get('/admin/invitations')->assertOk()->assertSee('LNS-2026-TEST-0001')->assertSee('LEXaiNOVA');
        $this->actingAs($admin)->get('/admin/invitations?status=revoked')->assertOk()->assertDontSee('LNS-2026-TEST-0001');
    }
}
