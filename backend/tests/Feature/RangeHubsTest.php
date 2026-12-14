<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\FieldLocation;
use App\Models\FieldOffer;
use App\Models\Hub;
use App\Models\PracticalEnrollment;
use App\Models\Satellite;
use App\Models\Setting;
use App\Models\SunKey;
use App\Models\User;
use App\Services\Field\Dispatch;
use App\Services\Field\FieldHubs;
use App\Services\Hubs;
use App\Services\Keys;
use App\Services\Relay\Handup;
use App\Services\Relay\SunPush;
use App\Support\Signature;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Illuminate\Testing\TestResponse;

/**
 * Round 10 (intent/32 decisions 126-140): range hubs by company code. A
 * company's console keeps its list in its satellite; the Sun takes only
 * codes the satellite is designated to, keeps RETAIL, serves the lists to
 * NexusLMS and every hub to the instructor DMZ; the push follows the codes.
 */
class RangeHubsTest extends IntakeTestCase
{
    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        $console = Console::create(['name' => 'LEXaiNOVA', 'manages_access' => true, 'hubs' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'viewer@example.test', 'companies' => null]);
        AccessRule::create(['user' => 'ops@example.test', 'companies' => null, 'hubs' => true]);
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

    /** This DMZ becomes a satellite designated to LNS (as the Sun's push meta says). */
    private function beSatellite(?array $codes = ['LNS']): void
    {
        SunKey::create(['key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        $this->signed('POST', '/v1/sun/batch', ['format_version' => '1', 'items' => [], 'meta' => ['push_seconds' => 60, 'schools' => [], 'company_codes' => $codes]],
            'sun_k', str_repeat('s', 48))->assertOk();
    }

    private function hub(array $more = []): array
    {
        return $more + ['format_version' => '1', 'company_code' => 'lns', 'name' => 'DFW Local', 'town' => 'Dallas', 'kind' => 'local', 'address' => '100 Range Rd, Dallas TX', 'msa_reference' => 'MSA-2027-01'];
    }

    public function test_a_console_keeps_only_its_satellites_codes(): void
    {
        $this->beSatellite();
        $this->assertSame(['LNS'], Hubs::designation());
        $this->asConsole('GET', '/v1/console/ping')->assertOk()->assertJsonPath('hubs', true)->assertJsonPath('hub_lists.company_codes', ['LNS']);

        $this->asConsole('POST', '/v1/console/hubs', $this->hub())->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->asConsole('POST', '/v1/console/hubs?as=viewer@example.test', $this->hub())->assertForbidden()->assertJsonPath('error', 'hubs_not_allowed');
        $this->asConsole('POST', '/v1/console/hubs?as=ops@example.test', $this->hub(['company_code' => 'OTH']))->assertForbidden()->assertJsonPath('error', 'code_not_designated');
        $this->asConsole('POST', '/v1/console/hubs?as=ops@example.test', $this->hub(['company_code' => 'RETAIL']))->assertForbidden()->assertJsonPath('error', 'code_not_designated');
        Console::query()->update(['hubs' => false]);
        $this->asConsole('POST', '/v1/console/hubs?as=ops@example.test', $this->hub())->assertForbidden()->assertJsonPath('error', 'hubs_not_allowed');
        Console::query()->update(['hubs' => true]);

        $id = $this->asConsole('POST', '/v1/console/hubs?as=ops@example.test', $this->hub())->assertCreated()
            ->assertJsonPath('data.company_code', 'LNS')->assertJsonPath('data.writable', true)->json('data.hub_id');
        $this->asConsole('POST', '/v1/console/hubs?as=ops@example.test', $this->hub(['name' => 'dfw local', 'town' => 'dallas']))->assertStatus(422)->assertJsonPath('error', 'name_taken');
        $this->asConsole('POST', '/v1/console/hubs?as=ops@example.test', array_diff_key($this->hub(), ['town' => 1]))->assertStatus(422)->assertJsonPath('error', 'invalid');
        // The same facility name in another town is another hub.
        $this->asConsole('POST', '/v1/console/hubs?as=ops@example.test', $this->hub(['town' => 'Fort Worth']))->assertCreated()->assertJsonPath('data.town', 'Fort Worth');
        $this->asConsole('PATCH', "/v1/console/hubs/{$id}?as=ops@example.test", ['format_version' => '1', 'kind' => 'remote', 'address' => '200 Range Rd'])->assertOk()
            ->assertJsonPath('data.kind', 'remote')->assertJsonPath('data.name', 'DFW Local');
        $this->asConsole('GET', '/v1/console/hubs?company_code=lns')->assertOk()->assertJsonCount(2, 'data');

        // Written here: handed up to the Sun with its newest state.
        $up = app(Handup::class)->answer()['hubs'];
        $this->assertSame([$id, 'remote', 'active'], [$up[0]['uid'], $up[0]['kind'], $up[0]['status']]);

        $this->asConsole('POST', "/v1/console/hubs/{$id}/remove?as=ops@example.test", ['format_version' => '1'])->assertStatus(422);
        $this->asConsole('POST', "/v1/console/hubs/{$id}/remove?as=ops@example.test", ['format_version' => '1', 'reason' => 'Range closed'])->assertOk()->assertJsonPath('data.status', 'removed');
        $this->assertDatabaseHas('audit_log', ['action' => 'hub_removed']);
    }

    public function test_the_sun_takes_a_hub_only_from_a_satellite_designated_to_its_code(): void
    {
        $lns = Satellite::create(['name' => 'lonestardmz', 'url' => 'https://lns.example', 'key_id' => 'k1', 'secret' => Crypt::encryptString(str_repeat('s', 48)), 'company_codes' => ['LNS']]);
        $state = ['uid' => 'hub_01jfakehub000000000000000', 'company_code' => 'LNS', 'name' => 'Conroe', 'kind' => 'remote', 'status' => 'active', 'state_at' => now()->format('Y-m-d\TH:i:s.uP')];
        $this->assertSame(0, app(Hubs::class)->fromSatellite($lns, [['company_code' => 'OTH'] + $state, ['company_code' => 'RETAIL'] + $state]));
        $this->assertSame(1, app(Hubs::class)->fromSatellite($lns, [$state]));
        $this->assertSame(['LNS', 'Conroe', false], [Hub::sole()->company_code, Hub::sole()->name, Hub::sole()->pending_handup]);
        // An older state never wins.
        app(Hubs::class)->fromSatellite($lns, [['name' => 'Old name', 'state_at' => now()->subHour()->format('Y-m-d\TH:i:s.uP')] + $state]);
        $this->assertSame('Conroe', Hub::sole()->name);
    }

    public function test_the_sun_pushes_each_satellite_its_codes_and_retail_and_serves_the_lists_to_nexuslms(): void
    {
        $hubs = app(Hubs::class);
        $hubs->create('LNS', ['name' => 'DFW Local', 'town' => 'Dallas', 'kind' => 'local'], 'admin@example.com');
        $hubs->create('OTH', ['name' => 'Tyler', 'kind' => 'remote'], 'admin@example.com');
        $retail = $hubs->create(Hub::RETAIL, ['name' => 'Eagle Gun Range', 'kind' => 'local'], 'admin@example.com');
        $lns = Satellite::create(['name' => 'lonestardmz', 'url' => 'https://lns.example', 'key_id' => 'k1', 'secret' => Crypt::encryptString(str_repeat('s', 48)), 'company_codes' => ['LNS']]);
        $batches = [];
        Http::fake(function ($r) use (&$batches) {
            $batches[] = json_decode($r->body(), true);

            return Http::response(['applied' => 1]);
        });
        $this->assertNull(app(SunPush::class)->push($lns)['error']);
        $sent = collect($batches)->flatMap(fn ($b) => $b['items'])->where('kind', 'hub')->pluck('data.name')->sort()->values()->all();
        $this->assertSame(['DFW Local', 'Eagle Gun Range'], $sent);
        $this->assertSame(['LNS'], $batches[0]['meta']['company_codes']);

        // NexusLMS: every list and RETAIL, then "unchanged" for the same hash.
        $lists = $this->signed('GET', '/v1/practical/hubs')->assertOk()->json();
        $this->assertSame([['DFW Local', 'Dallas']], array_map(fn ($h) => [$h['name'], $h['town']], $lists['lists']['LNS']));
        $this->assertSame([$retail->uid], array_column($lists['retail'], 'hub_id'));
        $this->signed('GET', '/v1/practical/hubs?hash='.$lists['hash'])->assertOk()->assertJsonPath('unchanged', true);
        $hubs->remove($retail, 'admin@example.com', 'MSA ended');
        $this->assertSame([], $this->signed('GET', '/v1/practical/hubs?hash='.$lists['hash'])->assertOk()->json('retail'));
    }

    public function test_a_satellite_designated_to_codes_gets_their_students_and_retail_students_only(): void
    {
        $enrol = function (int $n, ?string $ean) {
            $dmzId = $this->register($n, 'Test', "Student{$n}", "student{$n}@example.test")->assertOk()->json('dmz_student_id');
            $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [['id' => "e{$n}", 'type' => 'enrollment.created', 'occurred_at' => now()->toIso8601String(), 'payload' => [
                'dmz_student_id' => $dmzId, 'lms_user_id' => $n, 'lms_enrollment_id' => 100 + $n, 'lms_course_id' => 2, 'company_id' => null, 'ean' => $ean, 'status' => 'active']]]])->assertOk();

            return $dmzId;
        };
        $lnsStudent = $enrol(1, 'LNS-20261213-0001');
        $othStudent = $enrol(2, 'OTH-20261213-0002');
        $retailStudent = $enrol(3, null);
        $lns = Satellite::create(['name' => 'lonestardmz', 'url' => 'https://lns.example', 'key_id' => 'k1', 'secret' => Crypt::encryptString(str_repeat('s', 48)), 'company_codes' => ['LNS']]);
        $batches = [];
        Http::fake(function ($r) use (&$batches) {
            $batches[] = json_decode($r->body(), true);

            return Http::response(['applied' => 1]);
        });
        app(SunPush::class)->push($lns);
        $students = collect($batches)->flatMap(fn ($b) => $b['items'])->where('kind', 'student')->pluck('dmz_id')->unique()->sort()->values()->all();
        $this->assertEqualsCanonicalizing([$lnsStudent, $retailStudent], $students);
        $this->assertNotContains($othStudent, $students);
    }

    public function test_the_admin_keeps_retail_on_the_sun_and_designates_satellites(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('correct horse battery')]);
        Satellite::create(['name' => 'lonestardmz', 'url' => 'https://lns.example', 'key_id' => 'k1', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        $this->artisan('dmz:satellite:codes', ['name' => 'lonestardmz', 'codes' => ['lns']])->assertSuccessful();
        $this->assertSame(['LNS'], Satellite::sole()->company_codes);
        $this->artisan('dmz:satellite:codes', ['name' => 'lonestardmz', 'codes' => ['RETAIL']])->assertFailed();

        $this->actingAs($admin)->post('/admin/hubs', ['company_code' => 'retail', 'name' => 'Eagle Gun Range', 'town' => 'Lewisville', 'kind' => 'local'])->assertSessionHas('status');
        $this->post('/admin/hubs', ['company_code' => 'RETAIL', 'name' => 'eagle gun range', 'town' => 'lewisville', 'kind' => 'local'])->assertSessionHasErrors('name');
        $this->post('/admin/hubs', ['company_code' => 'RETAIL', 'name' => 'Eagle Gun Range', 'kind' => 'local'])->assertSessionHasErrors('town');
        $uid = Hub::sole()->uid;
        $this->post("/admin/hubs/{$uid}", ['name' => 'Eagle Gun Range', 'town' => 'Lewisville', 'kind' => 'remote'])->assertSessionHas('status');
        $this->get('/admin/hubs')->assertOk()->assertSee('RETAIL (the default list)')->assertSee('Eagle Gun Range')->assertSee('Lewisville')->assertSee('Remote');
        $this->get('/admin/satellites')->assertOk()->assertSee('LNS');
        $this->post("/admin/hubs/{$uid}/remove", ['reason' => 'Closed'])->assertSessionHas('status');
        $this->assertSame('removed', Hub::sole()->status);

        // The command enters a list at the Sun; the same facility and town again is skipped.
        $this->artisan('dmz:hub:add', ['code' => 'lns', 'facility' => 'DFW Local', 'town' => 'Dallas'])->assertSuccessful();
        $this->artisan('dmz:hub:add', ['code' => 'LNS', 'facility' => 'dfw local', 'town' => 'DALLAS'])->assertSuccessful();
        $this->artisan('dmz:hub:add', ['code' => 'RETAIL', 'facility' => 'Tyler', 'town' => 'Tyler', '--kind' => 'remote'])->assertSuccessful();
        $this->artisan('dmz:hub:add', ['code' => 'RETAIL', 'facility' => 'X', 'town' => 'Tyler'])->assertFailed();
        $this->assertSame(1, Hub::where('company_code', 'LNS')->count());
        $this->assertSame('remote', Hub::where('name', 'Tyler')->value('kind'));
    }

    public function test_the_instructor_dmz_seats_a_student_only_at_their_codes_hubs(): void
    {
        config(['dmz.kind' => 'instructor']);
        $date = now(config('dmz.local_timezone'))->addDays(7)->toDateString();
        FieldHubs::fromSun([
            ['hub_id' => 'hub_lns', 'company_code' => 'LNS', 'name' => 'DFW Local', 'kind' => 'local', 'status' => 'active'],
            ['hub_id' => 'hub_oth', 'company_code' => 'OTH', 'name' => 'DFW Local', 'kind' => 'local', 'status' => 'active'],
            ['hub_id' => 'hub_ret', 'company_code' => 'RETAIL', 'name' => 'Eagle Gun Range', 'kind' => 'local', 'status' => 'active'],
        ]);
        $this->assertSame(3, FieldLocation::count(), 'the same place for two companies is two hubs');
        $lesson = [['lesson_id' => 1, 'version' => 1, 'title' => 'Range', 'items' => [], 'required_documents' => []]];
        $make = fn (int $n, ?string $code, array $hubs) => PracticalEnrollment::create(['school_uid' => $this->school->uid, 'school_name' => 'Test School', 'lms_enrollment_id' => $n,
            'code' => "AAAA-AAAA-AAA{$n}", 'status' => 'open', 'company_code' => $code, 'student' => ['first_name' => "S{$n}", 'last_name' => 'X'], 'course' => ['id' => 5, 'title' => 'Level III'],
            'lessons' => $lesson, 'bundle_hash' => 'x', 'seq' => $n, 'preferences' => ['preferred_date' => $date, 'locations' => ['DFW Local'], 'hubs' => $hubs, 'entered_by' => 'student']]);
        $make(1, 'LNS', ['hub_lns']);
        $make(2, 'OTH', ['hub_lns']); // another company's hub: never used
        $make(3, null, ['hub_ret']);
        $out = app(Dispatch::class)->group('ops@example.com');
        $this->assertSame(['AAAA-AAAA-AAA2'], $out['no_location']);
        $placed = FieldOffer::with('location')->where('status', 'proposed')->get()->mapWithKeys(fn ($o) => [$o->students()->first()->enrollment->code => $o->location->uid])->all();
        $this->assertSame(['AAAA-AAAA-AAA1' => 'hub_lns', 'AAAA-AAAA-AAA3' => 'hub_ret'], $placed);

        // The company drops its hub: no longer used for new classes.
        FieldHubs::fromSun([['hub_id' => 'hub_lns', 'company_code' => 'LNS', 'name' => 'DFW Local', 'status' => 'removed']]);
        $this->assertFalse(FieldLocation::where('uid', 'hub_lns')->value('active'));
        $this->assertContains('AAAA-AAAA-AAA1', app(Dispatch::class)->group('ops@example.com')['no_location']);
    }

    public function test_the_instructor_dmz_takes_hubs_and_company_codes_from_the_suns_push(): void
    {
        config(['dmz.kind' => 'instructor']);
        SunKey::create(['key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        $item = ['kind' => 'practical_enrollment', 'seq' => 5, 'school' => ['uid' => $this->school->uid, 'name' => 'Test School'], 'lms_enrollment_id' => 9,
            'code' => 'BBBB-BBBB-BBB1', 'status' => 'open', 'customer_id' => null, 'company_code' => 'lns', 'student' => ['first_name' => 'A', 'last_name' => 'B', 'email' => null],
            'course' => ['id' => 5, 'title' => 'Level III'], 'lessons' => [], 'preferences' => ['preferred_date' => null, 'alternate_date' => null, 'locations' => ['DFW Local'], 'hubs' => ['hub_lns'], 'entered_by' => 'student']];
        $this->signed('POST', '/v1/sun/batch', ['format_version' => '1', 'items' => [$item], 'acks' => [], 'answers' => [],
            'hubs' => [['hub_id' => 'hub_lns', 'company_code' => 'LNS', 'name' => 'DFW Local', 'town' => 'Dallas', 'kind' => 'remote', 'address' => null, 'status' => 'active']]], 'sun_k', str_repeat('s', 48))
            ->assertOk()->assertJsonPath('hubs', 1);
        $this->assertSame(['LNS', ['hub_lns']], [PracticalEnrollment::sole()->company_code, PracticalEnrollment::sole()->preferences['hubs']]);
        $this->assertSame(['DFW Local', 'Dallas', 'LNS', 'remote'], [FieldLocation::sole()->name, FieldLocation::sole()->town, FieldLocation::sole()->company_code, FieldLocation::sole()->kind]);
        $this->assertSame('DFW Local, Dallas (LNS)', FieldLocation::sole()->label());
        $this->assertNull(Setting::get(Hubs::DESIGNATION));
    }
}
