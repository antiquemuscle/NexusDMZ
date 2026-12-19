<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\InboxItem;
use App\Models\Platform;
use App\Models\PlatformKey;
use App\Models\ProfileValue;
use App\Models\Report;
use App\Models\ReportEvent;
use App\Models\Satellite;
use App\Models\Setting;
use App\Models\User;
use App\Services\Enroll\Catalogs;
use App\Services\Enroll\Reports;
use App\Services\Enroll\SunInbox;
use App\Services\Keys;
use App\Services\Purge;
use App\Services\Relay\Handup;
use App\Services\Relay\SatelliteIntake;
use App\Support\Signature;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Testing\TestResponse;

/**
 * Round 3 (intent/32 decisions 52-80): a platform enrolls on a satellite,
 * the satellite hands the request up, the Sun splits it per school, the
 * school fetches and answers, and reports flow to consoles. One database
 * plays every part here, as the services are called directly.
 */
class Round3Test extends IntakeTestCase
{
    private string $token;

    private const SSN = '900-12-3456'; // a test SSN (decision 80)

    protected function setUp(): void
    {
        parent::setUp();
        $this->signed('PUT', '/v1/catalog', ['catalog' => [
            'courses' => [['id' => 2, 'title' => 'Test Course', 'state_course_id' => null]],
            'packages' => [],
            'fields' => [
                ['key' => 'ssn', 'label' => 'SSN', 'type' => 'text', 'required' => true, 'format' => 'ssn', 'sensitive' => true, 'acknowledgement' => false, 'options' => null, 'help_text' => null],
                ['key' => 'dob', 'label' => 'Date of birth', 'type' => 'date', 'required' => false, 'format' => null, 'sensitive' => false, 'acknowledgement' => false, 'options' => null, 'help_text' => null],
            ],
            'groups' => [['name' => 'Acme Security', 'company_id' => 'ACME']],
            'unpublished_course_ids' => [3],
            'unpublished_package_ids' => [],
        ]])->assertOk()->assertJsonPath('changed', true);
        $platform = Platform::create(['name' => 'AeA onboarding', 'school_uids' => [$this->school->uid]]);
        [, $this->token] = PlatformKey::issue($platform, 'test');
    }

    private function enroll(string $method, string $uri, array $body = [], ?string $token = null): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.($token ?? $this->token))->json($method, $uri, $body);
    }

    private function order(string $key, array $lines): array
    {
        return ['format_version' => '1', 'order_id' => "ORD-{$key}", 'idempotency_key' => $key, 'source' => 'onboarding', 'line_items' => $lines];
    }

    private function line(array $extra = []): array
    {
        return $extra + ['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'email' => 'test.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student', 'company_id' => 'ACME', 'profile' => ['ssn' => self::SSN, 'dob' => '1990-01-01']];
    }

    public function test_a_platform_key_reads_the_catalog_and_its_schools_only(): void
    {
        $this->enroll('GET', '/v1/enroll/ping', token: 'pk_nope.nope')->assertStatus(401);
        $this->enroll('GET', '/v1/enroll/ping')->assertOk()->assertJsonPath('schools.0.school_id', $this->school->uid);
        $catalog = $this->enroll('GET', '/v1/enroll/catalog')->assertOk()->json();
        $this->assertSame('Test Course', $catalog['schools'][0]['courses'][0]['title']);
        $this->assertContains(Catalogs::RETAIL, array_column($catalog['companies'], 'company_id'));
        $this->assertNotContains('INDEPENDENT', array_column($catalog['companies'], 'company_id'));
        $this->assertContains('ACME', array_column($catalog['companies'], 'company_id'));
    }

    public function test_an_order_carries_its_ean_and_retail_replaces_independent(): void
    {
        // User 2026-12-10: `ean` on the order or a line; INDEPENDENT is still read as RETAIL.
        $body = $this->order('kean', [$this->line(), $this->line(['course_id' => 4, 'ean' => 'EANTEST0002', 'company_id' => 'INDEPENDENT'])]) + ['ean' => 'EANTEST0001'];
        $receipt = $this->enroll('POST', '/v1/enroll/orders', $body)->assertStatus(202)->json('receipt');
        $lines = EnrollmentRequest::where('receipt', $receipt)->first()->lines;
        $this->assertSame(['EANTEST0001', 'EANTEST0002'], array_column($lines, 'ean'));
        // Round 8 (decision 117): a line with an EAN and no company is not RETAIL; its code is the EAN's first 3 letters.
        $this->assertSame(['ACME', null], array_column($lines, 'company_id'));
        $this->assertSame(['EAN', 'EAN'], array_column($lines, 'company_code'));
        // 2026-12-19: a wrong EAN holds the line for review instead of refusing the order.
        $this->enroll('POST', '/v1/enroll/orders', $this->order('kean2', [$this->line()]) + ['ean' => 'not an ean!'])->assertStatus(202)
            ->assertJsonPath('status', 'held')->assertJsonPath('lines.0.status', 'held')->assertJsonPath('lines.0.key', 'ean');
    }

    public function test_every_onboarding_line_takes_the_order_id_as_its_ean(): void
    {
        // Round 8 (intent/32 decisions 115-117, user 2026-12-11): on onboarding orders the order_id is the
        // EAN whatever the line's company; a line naming no company (or RETAIL) keeps none, with its code.
        $body = $this->order('kord', [$this->line(), $this->line(['course_id' => 4, 'company_id' => null]), $this->line(['course_id' => 4, 'company_id' => 'RETAIL'])]);
        $body['order_id'] = 'tst-2026-AB12-CD34';
        $receipt = $this->enroll('POST', '/v1/enroll/orders', $body)->assertStatus(202)->json('receipt');
        $lines = EnrollmentRequest::where('receipt', $receipt)->first()->lines;
        $this->assertSame(['tst-2026-AB12-CD34', 'tst-2026-AB12-CD34', 'tst-2026-AB12-CD34'], array_column($lines, 'ean'));
        $this->assertSame(['ACME', null, null], array_column($lines, 'company_id'));
        $this->assertSame(['TST', 'TST', 'TST'], array_column($lines, 'company_code'));

        // An order ID that does not start with 3 letters is still the EAN, with no code.
        $digits = $this->order('kdig', [$this->line(['company_id' => null])]);
        $digits['order_id'] = '12A-2026-0001';
        $receipt = $this->enroll('POST', '/v1/enroll/orders', $digits)->assertStatus(202)->json('receipt');
        $line = EnrollmentRequest::where('receipt', $receipt)->first()->lines[0];
        $this->assertSame('12A-2026-0001', $line['ean']);
        $this->assertNull($line['company_code']);

        // Only onboarding orders (user, 2026-12-11): a walk-in's order number is not an EAN.
        $walkIn = $this->order('kwalk', [$this->line()]);
        $walkIn['source'] = 'field';
        $walkIn['order_id'] = 'WALKIN-1001';
        $receipt = $this->enroll('POST', '/v1/enroll/orders', $walkIn)->assertStatus(202)->json('receipt');
        $line = EnrollmentRequest::where('receipt', $receipt)->first()->lines[0];
        $this->assertNull($line['ean'] ?? null);
        $this->assertNull($line['company_code']);
    }

    public function test_an_order_is_checked_line_by_line_and_is_idempotent(): void
    {
        $r = $this->enroll('POST', '/v1/enroll/orders', $this->order('k1', [
            $this->line(),
            $this->line(['course_id' => 3]),
            $this->line(['course_id' => 99]),
            $this->line(['company_id' => 'NOPE']),
            $this->line(['profile' => ['ssn' => self::SSN, 'dob' => 'yesterday']]),
        ]))->assertStatus(202);
        $receipt = $r->json('receipt');
        $this->assertNotNull($r->json('check_again_after'));
        $codes = array_map(fn ($l) => $l['code'] ?? $l['status'], $r->json('lines'));
        // Round 5: company IDs come from LEXaiNOVA, so a course line takes any; seat lines still need the company's group.
        $this->assertSame(['accepted', 'course_not_published', 'unknown_course', 'accepted', 'invalid_value'], $codes);
        $this->enroll('POST', '/v1/enroll/orders', $this->order('k1s', [$this->line(['type' => 'group_seats', 'quantity' => 5, 'company_id' => 'NOPE'])]))
            ->assertStatus(202)->assertJsonPath('lines.0.code', 'unknown_company');

        // The same body again: the same receipt. A different body: a conflict.
        $this->enroll('POST', '/v1/enroll/orders', $this->order('k1', [$this->line(), $this->line(['course_id' => 3]), $this->line(['course_id' => 99]), $this->line(['company_id' => 'NOPE']), $this->line(['profile' => ['ssn' => self::SSN, 'dob' => 'yesterday']])]))
            ->assertStatus(202)->assertJsonPath('receipt', $receipt);
        $this->enroll('POST', '/v1/enroll/orders', $this->order('k1', [$this->line()]))->assertStatus(409)->assertJsonPath('error', 'idempotency_conflict');

        // The SSN is held encrypted, never in the lines.
        $stored = EnrollmentRequest::where('receipt', $receipt)->first();
        $this->assertStringNotContainsString(self::SSN, json_encode($stored->lines));
        $this->assertStringNotContainsString(self::SSN, (string) $stored->getRawOriginal('sensitive'));
        $this->assertSame(self::SSN, $stored->sensitiveValues()['0']['ssn']);

        $this->enroll('GET', '/v1/enroll/orders/k1')->assertOk()->assertJsonPath('receipt', $receipt)->assertJsonPath('status', 'received');
        $this->enroll('GET', '/v1/enroll/orders/nope')->assertStatus(404);
    }

    public function test_a_school_the_platform_may_not_use_is_refused(): void
    {
        [$other] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'Other School');
        $this->enroll('POST', '/v1/enroll/orders', $this->order('k2', [$this->line(['school_id' => $other->uid])]))
            ->assertStatus(403);
    }

    /** The whole trip: satellite → Sun → school → Sun → satellite. */
    public function test_an_enrollment_goes_up_to_the_school_and_its_result_comes_back(): void
    {
        $receipt = $this->enroll('POST', '/v1/enroll/orders', $this->order('k3', [$this->line(), $this->line(['course_id' => 3])]))->json('receipt');
        $satellite = Satellite::create(['name' => 'testdmz', 'url' => 'https://testdmz.example.test', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);

        // The satellite's answer to a push hands the request up; the Sun collects it.
        $handup = app(Handup::class)->answer();
        $this->assertCount(1, $handup['enrollments']);
        app(SunInbox::class)->collect($satellite, $handup['enrollments']);
        app(SunInbox::class)->collect($satellite, $handup['enrollments']); // again: nothing new
        $this->assertSame(1, InboxItem::count());
        $this->assertSame(1, Report::where('kind', 'refused_enrollment')->count(), 'the unpublished course line is reported');

        // The school fetches it, with the SSN merged into the profile.
        $items = $this->signed('GET', '/v1/inbox?cycle_seconds=30')->assertOk()->json('items');
        $this->assertCount(1, $items);
        $this->assertSame(self::SSN, $items[0]['lines'][0]['profile']['ssn']);
        $this->assertSame('Acme Security', $items[0]['lines'][0]['company']);
        $this->assertSame(30, $this->school->fresh()->cycle_seconds);

        // The school answers: enrolled, the SSN skipped because it differs (a never-change key).
        Setting::put(Setting::NEVER_CHANGE, ['ssn']);
        $this->signed('POST', '/v1/inbox/results', ['results' => [['ref' => $items[0]['ref'], 'lines' => [[
            'index' => 0, 'status' => 'enrolled', 'login' => 'new', 'lms_user_id' => 501, 'enrollment_ids' => [9001],
            'skipped_values' => [['key' => 'ssn', 'reason' => 'Already filled in; left as it was.', 'differs' => true], ['key' => 'dob', 'reason' => 'Already filled in; left as it was.', 'differs' => false]],
        ]]]]])->assertOk()->assertJsonPath('done', 1);
        $item = InboxItem::first();
        $this->assertSame('done', $item->status);
        $this->assertNull($item->sensitive, 'the Sun drops the SSN once the school has it');
        $this->assertSame(1, Report::where('kind', 'never_change_mismatch')->count());
        $this->assertSame(0, Report::where('kind', 'skipped_value')->count(), 'the same value sent again is nothing to review');
        $this->assertStringNotContainsString(self::SSN, json_encode(Report::all()->toArray()));

        // The update for the satellite, then applied there: the request is finished and its SSN gone.
        $update = SunInbox::update($item->request);
        $this->assertSame('partial', $update['status']);
        $this->assertSame(['enrolled', 'refused'], array_column($update['lines'], 'status'));
        app(SatelliteIntake::class)->apply([$update]);
        $request = EnrollmentRequest::where('receipt', $receipt)->first();
        $this->assertSame('partial', $request->status);
        $this->assertNull($request->getRawOriginal('sensitive'));
        $this->assertNotNull($request->completed_at);
        $this->assertSame([], app(Handup::class)->answer()['enrollments'], 'collected: not handed up again');
        $this->enroll('GET', '/v1/enroll/orders/k3')->assertOk()->assertJsonPath('status', 'partial')->assertJsonPath('check_again_after', null);

        // The admin pages show it all, never the SSN.
        $this->actingAs(User::create(['name' => 'Test Admin', 'email' => 'admin@example.test', 'password' => bcrypt('a long test password')]));
        $page = $this->get('/admin/enrollments')->assertOk()->assertSee($receipt)->assertSee('AeA onboarding')->assertSee($item->ref);
        $this->assertStringNotContainsString(self::SSN, $page->getContent());
        $page = $this->get('/admin/reviews')->assertOk()->assertSee('never change mismatch')->assertSee('refused enrollment')->assertSee('ssn');
        $this->assertStringNotContainsString(self::SSN, $page->getContent());
    }

    public function test_reports_reach_consoles_with_report_access_and_need_a_reason_to_resolve(): void
    {
        $report = app(Reports::class)->raise('skipped_value', $this->school->id, 'A value for dob was not saved.', ['key' => 'dob']);
        $console = Console::create(['name' => 'LEXaiNOVA', 'manages_access' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'viewer@example.test', 'companies' => null, 'see_questions' => false, 'see_reports' => false]);
        AccessRule::create(['user' => 'reviewer@example.test', 'companies' => null, 'see_questions' => false, 'see_reports' => true]);

        $this->asConsole($key, 'GET', '/v1/console/reports')->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->asConsole($key, 'GET', '/v1/console/reports?as=viewer@example.test')->assertForbidden()->assertJsonPath('error', 'reports_not_allowed');
        $list = $this->asConsole($key, 'GET', '/v1/console/reports?as=reviewer@example.test')->assertOk()->json('data');
        $this->assertSame([$report->uid], array_column($list, 'uid'));

        $this->asConsole($key, 'GET', "/v1/console/reports/{$report->uid}?as=reviewer@example.test")->assertOk();
        $this->asConsole($key, 'POST', "/v1/console/reports/{$report->uid}/resolve?as=reviewer@example.test", ['reason' => ''])->assertStatus(422);
        $this->asConsole($key, 'POST', "/v1/console/reports/{$report->uid}/resolve?as=reviewer@example.test", ['reason' => 'The student corrected it.'])->assertOk()
            ->assertJsonPath('data.status', 'resolved')->assertJsonPath('data.resolved_by', 'reviewer@example.test');
        $this->asConsole($key, 'POST', "/v1/console/reports/{$report->uid}/resolve?as=reviewer@example.test", ['reason' => 'again'])->assertStatus(409);

        // The console's steps wait to go up to the Sun: viewed and resolved.
        $this->assertSame(['viewed', 'resolved'], array_column(app(Handup::class)->answer()['report_events'], 'action'));
    }

    public function test_profile_values_are_kept_with_sensitive_ones_encrypted(): void
    {
        $this->signed('PUT', '/v1/students/profile', ['lms_user_id' => 501, 'values' => [
            'ssn' => ['value' => self::SSN, 'sensitive' => true], 'dob' => ['value' => '1990-01-01', 'sensitive' => false],
        ]])->assertOk();
        $ssn = ProfileValue::where('key', 'ssn')->first();
        $this->assertStringNotContainsString(self::SSN, (string) $ssn->getRawOriginal('value'));
        $this->signed('PUT', '/v1/students/profile', ['lms_user_id' => 501, 'values' => ['dob' => ['value' => null, 'sensitive' => false]]])->assertOk();
        $this->assertSame(['ssn'], ProfileValue::pluck('key')->all());
    }

    public function test_a_purge_removes_the_students_profile_values_and_reports(): void
    {
        $dmzId = $this->register(501, 'Test', 'Student', 'test.student@example.test')->json('dmz_student_id');
        $this->signed('PUT', '/v1/students/profile', ['lms_user_id' => 501, 'values' => ['ssn' => ['value' => self::SSN, 'sensitive' => true]]])->assertOk();
        app(Reports::class)->raise('skipped_value', $this->school->id, 'A value for dob was not saved.', ['key' => 'dob'], 501);
        $this->assertSame($dmzId, Report::first()->dmz_id);

        app(Purge::class)->person($dmzId, 'test');
        $this->assertSame(0, ProfileValue::count());
        $this->assertSame(0, Report::count());
        $this->assertSame(0, ReportEvent::count());
    }

    private function asConsole(array $key, string $method, string $uri, array $body = []): TestResponse
    {
        $json = $method === 'GET' ? '' : json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($key[0], $key[1], $method, $uri, $json) as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call($method, $uri, [], [], [], $server, $json);
    }
}
