<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\CompanyLink;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\FeedItem;
use App\Models\Group;
use App\Models\Invitation;
use App\Models\Platform;
use App\Models\PlatformKey;
use App\Models\Satellite;
use App\Models\Seat;
use App\Models\SunKey;
use App\Models\User;
use App\Services\CompanyLinks;
use App\Services\Keys;
use App\Services\Relay\Handup;
use App\Services\Relay\SunPush;
use App\Support\Signature;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Round 6 (intent/32 decisions 81-91, 104-110): NexusLMS seats by their
 * permanent IDs at the DMZ; seats issued and revoked from an allowed
 * console travelling to NexusLMS like an enrollment; owed seats; a group
 * and seat named on an order or an invitation; company links to groups and
 * students made by LEXaiNOVA.
 */
class Round6Test extends IntakeTestCase
{
    private array $key;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->signed('PUT', '/v1/catalog', ['catalog' => [
            'courses' => [['id' => 2, 'title' => 'Federal Core', 'code' => 'FED-CORE', 'state_course_id' => null]],
            'packages' => [], 'fields' => [], 'groups' => [], 'unpublished_course_ids' => [], 'unpublished_package_ids' => [],
        ]])->assertOk();
        $console = Console::create(['name' => 'LEXaiNOVA', 'manages_access' => true, 'invites' => true, 'seats' => true, 'links' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'viewer@example.test', 'companies' => null, 'see_questions' => false]);
        AccessRule::create(['user' => 'seats@example.test', 'companies' => null, 'see_questions' => false, 'seats' => true, 'links' => true, 'invitations' => true]);
        $platform = Platform::create(['name' => 'AeA onboarding', 'school_uids' => [$this->school->uid]]);
        [, $this->token] = PlatformKey::issue($platform, 'test');
    }

    private function asConsole(string $method, string $uri, array $body = [], ?array $key = null): TestResponse
    {
        $key ??= $this->key;
        $json = $method === 'GET' ? '' : json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($key[0], $key[1], $method, $uri, $json) as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call($method, $uri, [], [], [], $server, $json);
    }

    private function events(array $list): void
    {
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => $list])->assertOk();
    }

    private function group(?string $company = null): void
    {
        $this->events([['id' => 'g1', 'type' => 'group.updated', 'occurred_at' => now()->subMinutes(5)->toIso8601String(),
            'payload' => ['lms_group_id' => 7, 'group_name' => 'GardaWorld', 'company_id' => $company, 'sharing' => 'shared', 'status' => 'active', 'managers' => 1]]]);
    }

    private function seatEvent(string $id, string $uid, string $status, array $more = []): array
    {
        return ['id' => $id, 'type' => 'seat.changed', 'occurred_at' => now()->toIso8601String(),
            'payload' => ['seat_id' => $uid, 'lms_group_id' => 7, 'lms_course_id' => 2, 'course_code' => 'FED-CORE', 'status' => $status, 'source' => 'console', 'issued_from' => 'LEXaiNOVA', 'issued_by' => 'seats@example.test'] + $more];
    }

    private function issue(array $extra = []): TestResponse
    {
        return $this->asConsole('POST', '/v1/console/seats?as=seats@example.test', $extra + [
            'format_version' => '1', 'request_id' => 'MSA-2027-0001', 'school_id' => $this->school->uid, 'lms_group_id' => 7, 'course_id' => 2, 'quantity' => 2, 'note' => 'MSA 2027',
        ]);
    }

    public function test_only_an_allowed_console_user_issues_seats(): void
    {
        $body = ['format_version' => '1', 'request_id' => 'MSA-2027-0001', 'school_id' => $this->school->uid, 'lms_group_id' => 7, 'course_id' => 2, 'quantity' => 2];
        $this->asConsole('POST', '/v1/console/seats', $body)->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->asConsole('POST', '/v1/console/seats?as=viewer@example.test', $body)->assertForbidden()->assertJsonPath('error', 'seats_not_allowed');
        Console::query()->update(['seats' => false]);
        $this->asConsole('POST', '/v1/console/seats?as=seats@example.test', $body)->assertForbidden()->assertJsonPath('error', 'seats_not_allowed');
        Console::query()->update(['seats' => true]);
        $this->issue()->assertStatus(422)->assertJsonPath('error', 'unknown_group');
        $this->group();
        $this->issue(['course_id' => 99])->assertStatus(422)->assertJsonPath('error', 'unknown_course');
    }

    /** The whole trip on the Sun: console → inbox → NexusLMS → results and seat events. */
    public function test_seats_issued_from_a_console_carry_their_ids_to_nexuslms_and_back(): void
    {
        $this->group('GWFS');
        $data = $this->issue()->assertStatus(202)->json('data');
        $uids = $data['seat_ids'];
        $this->assertCount(2, $uids);
        $this->assertSame($data['receipt'], $this->issue()->assertStatus(202)->json('data.receipt'), 'the same request again');
        $this->issue(['quantity' => 3])->assertStatus(409);
        $this->assertSame(['pending', 'pending'], Seat::orderBy('id')->pluck('status')->all());
        $this->events([['id' => 'c0', 'type' => 'group.seats', 'occurred_at' => now()->toIso8601String(),
            'payload' => ['lms_group_id' => 7, 'lms_course_id' => 2, 'total' => 0, 'used' => 0, 'remaining' => 0]]]);
        $this->assertSame(2, $this->asConsole('GET', '/v1/console/groups')->json('data.0.seats.0.pending'), 'pending seats are counted apart');

        // NexusLMS collects the request with the seat IDs made here.
        $item = $this->signed('GET', '/v1/inbox')->assertOk()->json('items.0');
        $this->assertSame(['seats', $uids, 'seats@example.test', 'LEXaiNOVA'], [$item['lines'][0]['type'], $item['lines'][0]['seat_ids'], $item['lines'][0]['by'], $item['lines'][0]['console']]);
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'], 'lines' => [
            ['index' => 0, 'status' => 'seats_added', 'seat_ids' => $uids],
        ]]]])->assertOk();
        $this->assertSame('completed', EnrollmentRequest::sole()->status, 'the Sun\'s own request settles');
        $this->events([$this->seatEvent('s1', $uids[0], 'available'), $this->seatEvent('s2', $uids[1], 'available')]);
        $this->assertSame([['available', null], ['available', null]], Seat::orderBy('id')->get()->map(fn ($s) => [$s->status, $s->pending_action])->all());

        // Revoked with the reason, applied by NexusLMS.
        $this->asConsole('POST', "/v1/console/seats/{$uids[1]}/revoke?as=seats@example.test", ['reason' => ''])->assertStatus(422);
        $this->asConsole('POST', "/v1/console/seats/{$uids[1]}/revoke?as=seats@example.test", ['reason' => 'Company left the MSA'])->assertStatus(202);
        $this->asConsole('POST', "/v1/console/seats/{$uids[1]}/revoke?as=seats@example.test", ['reason' => 'Again'])->assertStatus(409);
        $revoke = $this->signed('GET', '/v1/inbox')->json('items.0');
        $this->assertSame(['seat_revoke', $uids[1], 'Company left the MSA'], [$revoke['lines'][0]['type'], $revoke['lines'][0]['seat_id'], $revoke['lines'][0]['reason']]);
        // NexusLMS's answer, as it sends it: the revoke request settles.
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $revoke['ref'], 'lines' => [
            ['index' => 0, 'status' => 'seat_revoked', 'seat_id' => $uids[1]],
        ]]]])->assertOk();
        $this->assertSame('completed', EnrollmentRequest::where('kind', 'seats')->latest('id')->first()->status);
        $this->events([$this->seatEvent('s3', $uids[1], 'revoked', ['reason' => 'Company left the MSA', 'revoked_by' => 'seats@example.test'])]);
        $seat = $this->asConsole('GET', "/v1/console/seats/{$uids[1]}")->assertOk()->json('data');
        $this->assertSame(['revoked', 'Company left the MSA', null], [$seat['status'], $seat['reason'], $seat['pending']]);
        $this->assertSame(['available', 'revoked'], array_column($seat['history'], 'status'));
        $this->assertCount(2, $this->asConsole('GET', '/v1/console/seats?lms_group_id=7')->json('data'));
        $this->assertTrue(FeedItem::where('type', 'seat.changed')->exists());
    }

    public function test_a_refused_issue_never_existed(): void
    {
        $this->group();
        $uids = $this->issue()->json('data.seat_ids');
        $item = $this->signed('GET', '/v1/inbox')->json('items.0');
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'], 'lines' => [
            ['index' => 0, 'status' => 'refused', 'message' => 'No such course at this school.'],
        ]]]])->assertOk();
        $this->assertSame(['refused', 'refused'], Seat::whereIn('uid', $uids)->pluck('status')->all());
    }

    public function test_owed_seats_show_on_the_group_and_an_invitation_names_the_group_and_seat(): void
    {
        $this->group('GWFS');
        $this->events([['id' => 'c1', 'type' => 'group.seats', 'occurred_at' => now()->toIso8601String(),
            'payload' => ['lms_group_id' => 7, 'lms_course_id' => 2, 'total' => 1, 'used' => 1, 'remaining' => 0, 'owed' => 2]]]);
        $this->assertSame(2, $this->asConsole('GET', '/v1/console/groups')->json('data.0.seats.0.owed'));

        $uid = 'seat_'.strtolower((string) Str::ulid());
        $this->events([$this->seatEvent('a1', $uid, 'available')]);
        $invitation = ['format_version' => '1', 'invitation_id' => 'LNS-2026-SEAT-0001', 'company_id' => 'GWFS',
            'email' => 'test.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student',
            'lines' => [['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'lms_group_id' => 7, 'seat_id' => $uid]],
            'parts' => ['program' => 'Federal 2027']];
        $bad = $invitation;
        $bad['lines'][0]['lms_group_id'] = 99;
        $this->assertSame('unknown_group', $this->asConsole('POST', '/v1/console/invitations?as=seats@example.test', $bad)->assertStatus(422)->json('errors')['lines.0']['code']);
        $data = $this->asConsole('POST', '/v1/console/invitations?as=seats@example.test', $invitation)->assertCreated()->json('data');
        $this->assertSame(['program' => 'Federal 2027'], $data['parts']);

        // The order takes the invitation's group and seat; a group this DMZ doesn't know is refused.
        $line = ['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'email' => 'test.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student'];
        $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson('/v1/enroll/orders', ['format_version' => '1', 'order_id' => 'X-1', 'idempotency_key' => 'X-1',
            'line_items' => [$line + ['lms_group_id' => 99]]])->assertStatus(202)->assertJsonPath('lines.0.code', 'unknown_group');
        $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson('/v1/enroll/orders', ['format_version' => '1', 'order_id' => 'LNS-2026-SEAT-0001', 'idempotency_key' => 'LNS-2026-SEAT-0001',
            'invitation_id' => 'LNS-2026-SEAT-0001', 'line_items' => [$line]])->assertStatus(202);
        $request = EnrollmentRequest::where('invitation_uid', 'LNS-2026-SEAT-0001')->sole();
        $this->assertSame([7, $uid], [$request->lines[0]['lms_group_id'], $request->lines[0]['seat_id']]);
        $this->assertSame(['program' => 'Federal 2027'], Invitation::sole()->parts);
    }

    public function test_lexainova_links_a_group_to_a_company_and_removing_it_restores_nexuslms_company(): void
    {
        $this->group('LMSCO');
        $body = ['format_version' => '1', 'kind' => 'group', 'school_id' => $this->school->uid, 'lms_group_id' => 7, 'company_id' => 'GWFS', 'note' => 'Per MSA'];
        $this->asConsole('POST', '/v1/console/company-links?as=viewer@example.test', $body)->assertForbidden()->assertJsonPath('error', 'links_not_allowed');
        $link = $this->asConsole('POST', '/v1/console/company-links?as=seats@example.test', $body)->assertCreated()->json('data');
        $this->asConsole('POST', '/v1/console/company-links?as=seats@example.test', $body)->assertOk();
        $this->assertSame(['GWFS', 'dmz'], [Group::sole()->company_id, Group::sole()->company_source]);
        $this->assertSame('GWFS', FeedItem::where('type', 'group.linked')->latest('id')->first()->data['company_id']);

        $this->asConsole('POST', "/v1/console/company-links/{$link['link_id']}/remove?as=seats@example.test", ['reason' => ''])->assertStatus(422);
        $this->asConsole('POST', "/v1/console/company-links/{$link['link_id']}/remove?as=seats@example.test", ['reason' => 'Wrong company'])->assertOk()->assertJsonPath('data.status', 'removed');
        $this->assertSame(['LMSCO', 'lms'], [Group::sole()->company_id, Group::sole()->company_source]);
    }

    public function test_a_student_linked_to_a_company_is_seen_by_that_company(): void
    {
        $dmzId = $this->register(41, 'Test', 'Student', 'linked.student@example.test')->assertOk()->json('dmz_student_id');
        $this->events([['id' => 'e1', 'type' => 'enrollment.created', 'occurred_at' => now()->toIso8601String(), 'payload' => [
            'dmz_student_id' => $dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'lms_course_id' => 2, 'company_id' => null, 'status' => 'active']]]);
        $gwfs = Console::create(['name' => 'GWFS console']);
        ConsoleScope::create(['console_id' => $gwfs->id, 'school_id' => $this->school->id, 'company_id' => 'GWFS']);
        $issued = app(Keys::class)->issueConsole($gwfs);
        $key = [$issued['key']->key_id, $issued['secret']];
        $this->assertCount(0, $this->asConsole('GET', '/v1/console/students', [], $key)->json('data'));

        $this->asConsole('POST', '/v1/console/company-links?as=seats@example.test', ['format_version' => '1', 'kind' => 'student', 'dmz_student_id' => $dmzId, 'company_id' => 'GWFS'])->assertCreated();
        $this->assertSame([$dmzId], array_column($this->asConsole('GET', '/v1/console/students', [], $key)->json('data'), 'dmz_student_id'));
        $this->assertCount(1, $this->asConsole('GET', '/v1/console/enrollments', [], $key)->json('data'));
    }

    public function test_a_satellite_hands_its_links_and_seat_requests_up_to_the_sun(): void
    {
        SunKey::create(['key_id' => 'sunk_test', 'secret' => Crypt::encryptString(str_repeat('k', 48))]);
        $this->group('GWFS');
        $this->issue()->assertStatus(202);
        $this->asConsole('POST', '/v1/console/company-links?as=seats@example.test', ['format_version' => '1', 'kind' => 'group', 'school_id' => $this->school->uid, 'lms_group_id' => 7, 'company_id' => 'PROSEGUR'])->assertCreated();
        $this->assertSame('GWFS', Group::sole()->company_id, 'a satellite waits for the Sun');

        $handup = app(Handup::class)->answer();
        $this->assertSame('LEXaiNOVA', $handup['enrollments'][0]['platform']);
        $this->assertSame('seats', $handup['enrollments'][0]['lines'][0]['type']);
        $this->assertSame('PROSEGUR', $handup['company_links'][0]['company_id']);

        // The same DMZ as the Sun: it takes the link and applies it.
        SunKey::query()->delete();
        CompanyLink::query()->delete();
        $satellite = Satellite::create(['name' => 'testdmz', 'url' => 'https://testdmz.example.test', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        app(CompanyLinks::class)->fromSatellite($satellite, $handup['company_links']);
        $this->assertSame(['PROSEGUR', 'dmz'], [Group::sole()->company_id, Group::sole()->company_source]);
        $this->assertFalse(CompanyLink::sole()->pending_handup);
    }

    public function test_an_invitation_written_on_the_sun_is_pushed_to_satellites(): void
    {
        $this->group();
        $this->asConsole('POST', '/v1/console/invitations?as=seats@example.test', ['format_version' => '1', 'invitation_id' => 'LNS-2026-SUN-0001', 'company_id' => 'GWFS',
            'email' => 'test.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student',
            'lines' => [['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'lms_group_id' => 7]]])->assertCreated();
        $inv = Invitation::sole();
        $this->assertFalse($inv->pending_handup, 'no Sun to hand it to');
        $this->assertNotNull($inv->seq);

        $satellite = Satellite::create(['name' => 'testdmz', 'url' => 'https://testdmz.example.test', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        $sent = [];
        Http::fake(function ($r) use (&$sent) {
            foreach (json_decode($r->body(), true)['items'] as $item) {
                $sent[] = $item['kind'].':'.($item['data']['uid'] ?? '');
            }

            return Http::response(['applied' => 1]);
        });
        app(SunPush::class)->push($satellite);
        $this->assertContains('invitation:LNS-2026-SUN-0001', $sent);
    }

    /** Through the real satellite endpoint, not a fake: every kind the Sun pushes is taken. */
    public function test_a_satellite_takes_the_suns_invitations_group_links_and_company_links(): void
    {
        $this->group('LMSCO');
        $this->asConsole('POST', '/v1/console/invitations?as=seats@example.test', ['format_version' => '1', 'invitation_id' => 'LNS-2026-SUN-0002', 'company_id' => 'GWFS',
            'email' => 'test.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student',
            'lines' => [['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'lms_group_id' => 7]], 'parts' => ['program' => 'X']])->assertCreated();
        $this->asConsole('POST', '/v1/console/company-links?as=seats@example.test', ['format_version' => '1', 'kind' => 'group', 'school_id' => $this->school->uid, 'lms_group_id' => 7, 'company_id' => 'GWFS'])->assertCreated();
        $satellite = Satellite::create(['name' => 'testdmz', 'url' => 'https://sat.example', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        $batches = [];
        Http::fake(function ($r) use (&$batches) {
            $batches[] = $r->body();

            return Http::response(['applied' => 1]);
        });
        $this->assertNull(app(SunPush::class)->push($satellite)['error']);
        $kinds = collect($batches)->flatMap(fn ($b) => array_column(json_decode($b, true)['items'], 'kind'))->unique()->values()->all();
        foreach (['invitation', 'group_link', 'company_link'] as $kind) {
            $this->assertContains($kind, $kinds);
        }

        Artisan::call('migrate:fresh');
        SunKey::create(['key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        foreach ($batches as $body) {
            $this->signed('POST', '/v1/sun/batch', json_decode($body, true), 'sun_k', str_repeat('s', 48))->assertOk();
        }
        $this->assertSame(['program' => 'X'], Invitation::sole()->parts);
        $this->assertSame(['GWFS', 'dmz'], [Group::sole()->company_id, Group::sole()->company_source]);
        $this->assertSame('GWFS', CompanyLink::sole()->company_id);
    }

    public function test_the_admin_page_shows_seats_and_links(): void
    {
        $this->group('GWFS');
        $uid = $this->issue()->json('data.seat_ids.0');
        $this->asConsole('POST', '/v1/console/company-links?as=seats@example.test', ['format_version' => '1', 'kind' => 'group', 'school_id' => $this->school->uid, 'lms_group_id' => 7, 'company_id' => 'PROSEGUR'])->assertCreated();
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('correct horse battery')]);
        $this->actingAs($admin)->get('/admin/invitations')->assertOk()->assertSee($uid)->assertSee('PROSEGUR')->assertSee('pending');
    }
}
