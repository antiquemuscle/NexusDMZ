<?php

namespace Tests\Feature;

use App\Mail\ReviewAlertMail;
use App\Models\AccessRule;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\OrderReview;
use App\Models\Platform;
use App\Models\PlatformKey;
use App\Models\Report;
use App\Models\Setting;
use App\Models\User;
use App\Services\Enroll\OrderReviews;
use App\Services\Enroll\RequestUpdate;
use App\Services\Enroll\SunInbox;
use App\Services\Keys;
use App\Services\Relay\Handup;
use App\Support\Signature;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Order review (user, 2026-12-19): a best guess at each value first; a line
 * that still can't go on waits at its DMZ for Command Center, which
 * resubmits it corrected or rejects it; the platform sending it again
 * closes it; a line the school refuses goes to review with its reason.
 * Every line either goes on or waits for review. Test values only.
 */
class OrderReviewTest extends IntakeTestCase
{
    private const SSN = '900-12-3456'; // a test SSN (decision 80)

    private string $token;

    private array $key;

    protected function setUp(): void
    {
        parent::setUp();
        $states = ['AL', 'FL', 'MO', 'TN', 'TX'];
        $field = fn (string $key, string $label, string $type, array $extra = []) => $extra + ['key' => $key, 'label' => $label, 'type' => $type, 'required' => false, 'format' => null, 'sensitive' => false, 'acknowledgement' => false, 'options' => null, 'help_text' => null];
        $this->signed('PUT', '/v1/catalog', ['catalog' => [
            'courses' => [['id' => 2, 'title' => 'Test Course', 'state_course_id' => null]],
            'packages' => [],
            'fields' => [
                $field('ssn', 'SSN', 'text', ['required' => true, 'format' => 'ssn', 'sensitive' => true]),
                $field('dl_number', 'Driver License Number', 'text', ['sensitive' => true]),
                $field('ltc_state', 'LTC Issuing State', 'choice', ['options' => $states]),
                $field('address_state', 'Address State', 'choice', ['options' => $states]),
                $field('cert_suffix', 'Certificate Suffix', 'choice', ['options' => ['Jr', 'Sr', 'II', 'III']]),
                $field('emergency_contact_phone', 'Emergency Contact Phone', 'text', ['format' => 'phone']),
                $field('zip', 'ZIP', 'text', ['format' => 'zip']),
                $field('dob', 'Date of birth', 'date'),
                $field('us_citizen', 'US citizen', 'yes_no'),
            ],
            'groups' => [],
            'unpublished_course_ids' => [],
            'unpublished_package_ids' => [],
        ]])->assertOk();
        $platform = Platform::create(['name' => 'AeA onboarding', 'school_uids' => [$this->school->uid]]);
        [, $this->token] = PlatformKey::issue($platform, 'test');

        $console = Console::create(['name' => 'Command Center', 'students' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'ops@example.test', 'companies' => null, 'see_questions' => false, 'students' => true]);
        AccessRule::create(['user' => 'viewer@example.test', 'companies' => null, 'see_questions' => false]);
    }

    private function order(string $key, array $lines, string $orderId = 'TST-20261219-0001'): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)->postJson('/v1/enroll/orders', [
            'format_version' => '1', 'order_id' => $orderId, 'idempotency_key' => $key, 'source' => 'onboarding', 'line_items' => $lines,
        ]);
    }

    private function line(array $profile = [], array $extra = []): array
    {
        return $extra + ['school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'email' => 'test.student@example.test',
            'first_name' => 'Test', 'last_name' => 'Student', 'profile' => $profile + ['ssn' => self::SSN]];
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

    public function test_values_are_put_in_their_fields_form_before_anything_is_held(): void
    {
        // The refusals seen on 2026-12-18: "SR", "TEXAS", phones with a leading 1 or in other punctuation.
        $r = $this->order('g1', [$this->line([
            'ssn' => '900 12 3456', 'ltc_state' => 'TEXAS', 'address_state' => 'tx', 'cert_suffix' => 'SR.',
            'emergency_contact_phone' => '1 555.010.0123', 'zip' => '2134', 'dob' => '01/02/1990', 'us_citizen' => 'Yes',
        ], ['email' => '  Test.Student@Example.TEST ', 'state' => 'Texas', 'phone' => '+1 (555) 010-0199', 'language' => 'English'])])
            ->assertStatus(202)->assertJsonPath('status', 'received')->assertJsonPath('lines.0.status', 'accepted');
        $this->assertEqualsCanonicalizing(['ssn', 'ltc_state', 'address_state', 'cert_suffix', 'emergency_contact_phone', 'zip', 'dob', 'us_citizen', 'email', 'state', 'phone', 'language'], $r->json('lines.0.adjusted'));
        $request = EnrollmentRequest::sole();
        $line = $request->lines[0];
        $this->assertEquals(['ltc_state' => 'TX', 'address_state' => 'TX', 'cert_suffix' => 'Sr', 'emergency_contact_phone' => '(555)010-0123', 'zip' => '02134', 'dob' => '1990-01-02', 'us_citizen' => true],
            array_intersect_key($line['profile'], array_flip(['ltc_state', 'address_state', 'cert_suffix', 'emergency_contact_phone', 'zip', 'dob', 'us_citizen'])));
        $this->assertSame(['test.student@example.test', 'TX', '(555)010-0199', 'en'], [$line['email'], $line['state'], $line['phone'], $line['language']]);
        $this->assertSame(self::SSN, $request->sensitiveValues()[0]['ssn']);
        $this->assertSame(0, OrderReview::count());
    }

    public function test_a_line_that_cant_be_made_right_waits_for_review_and_the_others_go_on(): void
    {
        // "TE" could be Texas or Tennessee: never guessed. A 9-digit phone, a bad SSN, a dob in no known form.
        $r = $this->order('h1', [
            $this->line(['address_state' => 'TE', 'emergency_contact_phone' => '555-010-012', 'ssn' => '900-12-345', 'dl_number' => 'D1234567', 'dob' => 'last spring']),
            $this->line([], ['email' => 'second.student@example.test']),
        ])->assertStatus(202)->assertJsonPath('status', 'received');
        $this->assertSame(['held', 'accepted'], array_column($r->json('lines'), 'status'));
        $this->assertSame('invalid_value', $r->json('lines.0.code'));
        $this->assertStringStartsWith('Held for review', $r->json('lines.0.message'));
        $this->assertEqualsCanonicalizing(['address_state', 'emergency_contact_phone', 'ssn', 'dob'], array_column($r->json('lines.0.problems'), 'key'));

        $review = OrderReview::sole();
        $this->assertSame(['open', 'intake', 'test.student@example.test'], [$review->status, $review->stage, $review->email]);
        // A wrong sensitive value is never kept; a good one is kept encrypted, and nowhere in the clear.
        $this->assertSame(['dl_number' => 'on_file', 'ssn' => 'reenter'], collect($review->sensitive_keys)->sortKeys()->all());
        $this->assertSame(['dl_number' => 'D1234567'], $review->sensitiveValues());
        $this->assertStringNotContainsString('D1234567', json_encode($review->line).json_encode(EnrollmentRequest::sole()->lines));
        $this->assertSame('TE', $review->line['profile']['address_state'], 'a wrong plain value stays as sent, for the reviewer');
        // Only the good line is handed up with sensitive values; the held one goes up as kept back.
        $handup = app(Handup::class)->answer()['enrollments'][0];
        $this->assertSame([1], array_map('intval', array_keys((array) $handup['sensitive'])));
        $this->assertSame('held', $handup['results'][0]['status']);
    }

    public function test_command_center_reads_corrects_and_resubmits_a_held_line(): void
    {
        $this->order('c1', [$this->line(['ltc_state' => 'TE', 'ssn' => 'nine digits', 'dl_number' => 'D1234567'])])
            ->assertStatus(202)->assertJsonPath('status', 'held')->assertJsonPath('check_again_after', 900);
        // The Sun hears of it (one database plays every part here): a report points to the review.
        app(SunInbox::class)->collect(null, app(Handup::class)->answer()['enrollments']);
        $report = Report::sole();
        $this->assertSame('refused_enrollment', $report->kind);
        $review = OrderReview::sole();
        $this->assertStringContainsString($review->uid, $report->summary);

        $this->asConsole('GET', '/v1/console/reviews')->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->asConsole('GET', '/v1/console/reviews?as=viewer@example.test')->assertForbidden();
        $this->asConsole('GET', '/v1/console/reviews?as=ops@example.test')->assertOk()->assertJsonPath('data.0.uid', $review->uid)
            ->assertJsonPath('data.0.problems.0.key', 'ltc_state');
        $shown = $this->asConsole('GET', "/v1/console/reviews/{$review->uid}?as=ops@example.test")->assertOk();
        $this->assertSame('TE', $shown->json('data.profile.ltc_state'));
        $this->assertSame([['key' => 'dl_number', 'status' => 'on_file'], ['key' => 'ssn', 'status' => 'reenter']],
            collect($shown->json('data.sensitive'))->sortBy('key')->map(fn ($s) => array_intersect_key($s, ['key' => 1, 'status' => 1]))->values()->all());
        $this->assertStringNotContainsString('D1234567', $shown->getContent());
        $this->assertContains('ltc_state', array_column($shown->json('data.fields'), 'key'));

        // Still wrong: nothing is sent, every problem comes back.
        $this->asConsole('POST', "/v1/console/reviews/{$review->uid}/resubmit?as=ops@example.test", ['profile' => ['ltc_state' => 'Tennessee']])
            ->assertStatus(422)->assertJsonPath('problems.0.key', 'ssn');
        $this->assertSame(1, EnrollmentRequest::count());

        // Corrected: a new order for the platform, with the kept value and the re-entered one.
        $ok = $this->asConsole('POST', "/v1/console/reviews/{$review->uid}/resubmit?as=ops@example.test", ['profile' => ['ltc_state' => 'texas', 'ssn' => '900123456'], 'note' => 'Called the student.'])
            ->assertStatus(202)->assertJsonPath('data.status', 'resubmitted')->assertJsonPath('order.status', 'received');
        $new = EnrollmentRequest::where('receipt', $ok->json('order.receipt'))->sole();
        $this->assertSame([$review->platform_id, 'TST-20261219-0001', 'review:'.$review->uid], [$new->platform_id, $new->order_id, $new->idempotency_key]);
        $this->assertSame('TX', $new->lines[0]['profile']['ltc_state']);
        $this->assertSame(['ssn' => self::SSN, 'dl_number' => 'D1234567'], collect($new->sensitiveValues()[0])->sortKeys()->reverse()->all());
        $review->refresh();
        $this->assertSame(['resubmitted', 'ops@example.test', 'Called the student.', null], [$review->status, $review->resolved_by, $review->resolution, $review->sensitive]);
        $this->assertSame('resolved', $report->fresh()->status);
        // The platform's own receipt says where the line went.
        $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson('/v1/enroll/orders/c1')->assertOk()
            ->assertJsonPath('status', 'reviewed')->assertJsonPath('lines.0.status', 'resubmitted')->assertJsonPath('lines.0.receipt', $new->receipt);
        $this->asConsole('POST', "/v1/console/reviews/{$review->uid}/resubmit?as=ops@example.test", [])->assertStatus(409)->assertJsonPath('error', 'closed');
    }

    public function test_the_platform_sending_the_student_again_closes_the_review(): void
    {
        $this->order('s1', [$this->line(['cert_suffix' => 'Senior'])])->assertJsonPath('status', 'held');
        // Sent again under a new order ID (a new EAN), now right.
        $this->order('s2', [$this->line(['cert_suffix' => 'Sr'])], 'TST-20261219-0002')->assertJsonPath('lines.0.status', 'accepted');
        $review = OrderReview::sole();
        $this->assertSame('superseded', $review->status);
        $this->assertSame(EnrollmentRequest::where('idempotency_key', 's2')->value('receipt'), $review->new_receipt);
        $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson('/v1/enroll/orders/s1')->assertJsonPath('lines.0.status', 'superseded');
        // Another course for the same student closes nothing.
        $this->order('s3', [$this->line(['cert_suffix' => 'Senior'])], 'TST-20261219-0003');
        $this->order('s4', [$this->line([], ['course_id' => 2, 'type' => 'extension'])], 'TST-20261219-0004');
        $this->assertSame(1, OrderReview::where('status', 'open')->count());
    }

    public function test_a_line_the_school_refuses_goes_to_review_with_its_reason(): void
    {
        $receipt = $this->order('r1', [$this->line(['dl_number' => 'D1234567'])])->json('receipt');
        $request = EnrollmentRequest::where('receipt', $receipt)->sole();
        RequestUpdate::apply(['receipt' => $receipt, 'status' => 'refused', 'lines' => [['index' => 0, 'status' => 'refused', 'message' => 'The course is full.']]]);
        $review = OrderReview::sole();
        $this->assertSame(['school', 'The course is full.'], [$review->stage, $review->problems[0]['message']]);
        // The values went to the school with the request: sensitive ones are entered again.
        $this->assertSame(['ssn' => 'reenter', 'dl_number' => 'reenter'], $review->sensitive_keys);
        $this->assertNull($request->fresh()->sensitive);
        $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson('/v1/enroll/orders/r1')
            ->assertJsonPath('status', 'held')->assertJsonPath('lines.0.status', 'held')->assertJsonPath('lines.0.message', 'Held for review at Command Center: The course is full.');
        // The same news again opens nothing more.
        RequestUpdate::apply(['receipt' => $receipt, 'status' => 'refused', 'lines' => [['index' => 0, 'status' => 'refused', 'message' => 'The course is full.']]]);
        $this->assertSame(1, OrderReview::count());
    }

    public function test_rejecting_needs_a_reason_and_closes_the_review(): void
    {
        $this->order('j1', [$this->line(['address_state' => 'Atlantis'])]);
        $uid = OrderReview::sole()->uid;
        $this->asConsole('POST', "/v1/console/reviews/{$uid}/reject?as=ops@example.test", ['reason' => ' '])->assertStatus(422);
        $this->asConsole('POST', "/v1/console/reviews/{$uid}/reject?as=ops@example.test", ['reason' => 'Duplicate of an order already enrolled.'])
            ->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->asConsole('GET', '/v1/console/reviews?as=ops@example.test')->assertOk()->assertJsonCount(0, 'data');
        $this->asConsole('GET', '/v1/console/reviews?as=ops@example.test&status=closed')->assertOk()->assertJsonPath('data.0.uid', $uid);
        $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson('/v1/enroll/orders/j1')
            ->assertJsonPath('status', 'reviewed')->assertJsonPath('lines.0.status', 'rejected')->assertJsonPath('lines.0.message', 'Duplicate of an order already enrolled.');
    }

    public function test_the_sun_emails_only_when_review_alerts_are_set(): void
    {
        Mail::fake();
        $this->order('m1', [$this->line(['address_state' => 'TE'])]);
        app(SunInbox::class)->collect(null, app(Handup::class)->answer()['enrollments']);
        Mail::assertNothingSent();

        $this->artisan('dmz:review-alerts', ['addresses' => ['Support@Example.test']])->assertSuccessful();
        $this->assertSame(['support@example.test'], Setting::get(OrderReviews::ALERT_TO));
        $this->order('m2', [$this->line(['address_state' => 'TE'], ['email' => 'other.student@example.test'])], 'TST-20261219-0009');
        app(SunInbox::class)->collect(null, app(Handup::class)->answer()['enrollments']);
        Mail::assertSent(ReviewAlertMail::class, fn ($m) => $m->hasTo('support@example.test') && $m->orderId === 'TST-20261219-0009' && count($m->lines) === 1);
        $this->artisan('dmz:review-alerts', ['--off' => true])->assertSuccessful();
        $this->assertSame([], Setting::get(OrderReviews::ALERT_TO));
    }

    public function test_lines_refused_before_order_review_are_backfilled(): void
    {
        // As LoneStar's were on 2026-12-18: refused at intake, one of them since sent again and enrolled.
        $platform = Platform::sole();
        $make = fn (string $key, string $email, string $status, array $result) => EnrollmentRequest::create([
            'receipt' => 'enr_'.strtolower((string) Str::ulid()), 'platform_id' => $platform->id, 'idempotency_key' => $key,
            'body_hash' => 'x', 'order_id' => $key, 'source' => 'onboarding', 'status' => $status,
            'lines' => [['index' => 0, 'school_id' => $this->school->uid, 'type' => 'course', 'course_id' => 2, 'email' => $email, 'profile' => ['ltc_state' => 'TEXAS'], 'sensitive_keys' => ['ssn']]],
            'results' => [['index' => 0] + $result],
        ]);
        $make('OLD-1', 'first.student@example.test', 'refused', ['status' => 'refused', 'code' => 'invalid_value', 'message' => 'LTC Issuing State must be one of its options.', 'key' => 'ltc_state']);
        $make('OLD-2', 'second.student@example.test', 'refused', ['status' => 'refused', 'code' => 'invalid_value', 'message' => 'LTC Issuing State must be one of its options.', 'key' => 'ltc_state']);
        $make('OLD-3', 'second.student@example.test', 'completed', ['status' => 'enrolled', 'lms_user_id' => 5]);

        $this->artisan('dmz:reviews:backfill', ['--dry-run' => true])->expectsOutputToContain('Would open 2')->assertSuccessful();
        $this->assertSame(0, OrderReview::count());
        $this->artisan('dmz:reviews:backfill')->assertSuccessful();
        $this->assertSame(['first.student@example.test' => 'open', 'second.student@example.test' => 'superseded'], OrderReview::pluck('status', 'email')->all());
        $this->assertSame(['ssn' => 'reenter'], OrderReview::where('status', 'open')->sole()->sensitive_keys);
        $this->artisan('dmz:reviews:backfill')->assertSuccessful();
        $this->assertSame(2, OrderReview::count(), 'run again, nothing more');
    }

    public function test_dmz_admins_work_held_lines_on_the_order_reviews_page(): void
    {
        $this->order('a1', [$this->line(['ltc_state' => 'TE', 'ssn' => 'bad', 'dl_number' => 'D1234567'])]);
        $review = OrderReview::sole();
        $exec = User::create(['name' => 'Admin', 'email' => 'admin@example.test', 'password' => Hash::make('correct horse battery'), 'level' => 'EXEC']);
        $seer = User::create(['name' => 'Ops', 'email' => 'ops.admin@example.test', 'password' => Hash::make('correct horse battery'), 'level' => 'OPS']);

        $this->actingAs($seer)->get('/admin/order-reviews')->assertOk()->assertSee($review->uid);
        $page = $this->actingAs($seer)->get("/admin/order-reviews/{$review->uid}")->assertOk()->assertSee('re-enter')->assertSee('on file');
        $this->assertStringNotContainsString('D1234567', $page->getContent());
        $this->actingAs($seer)->post("/admin/order-reviews/{$review->uid}/reject", ['reason' => 'x'])->assertForbidden();

        $this->flushSession(); // another admin signs in

        // Still wrong: nothing sent, and the typed SSN is not kept for the form.
        $this->actingAs($exec)->post("/admin/order-reviews/{$review->uid}/resubmit", ['line' => ['email' => 'test.student@example.test'], 'profile' => ['ltc_state' => 'TE', 'ssn' => '900123456', 'dl_number' => '']])
            ->assertRedirect('/admin/order-reviews/'.$review->uid)->assertSessionHas('status', 'Not sent: the line still has problems.')->assertSessionHas('problems')->assertSessionMissing('_old_input.profile.ssn');
        $this->assertSame(1, EnrollmentRequest::count());
        // Corrected: the SSN typed, the licence left blank (kept on file).
        $this->actingAs($exec)->post("/admin/order-reviews/{$review->uid}/resubmit", ['line' => ['email' => 'test.student@example.test', 'phone' => ''], 'profile' => ['ltc_state' => 'TX', 'ssn' => '900123456', 'dl_number' => ''], 'note' => 'Checked with the student.'])
            ->assertRedirect("/admin/order-reviews/{$review->uid}");
        $review->refresh();
        $this->assertSame(['resubmitted', 'admin@example.test'], [$review->status, $review->resolved_by]);
        $new = EnrollmentRequest::where('receipt', $review->new_receipt)->sole();
        $this->assertSame(['ssn' => self::SSN, 'dl_number' => 'D1234567'], collect($new->sensitiveValues()[0])->sortKeys()->reverse()->all());
        $this->assertSame('TX', $new->lines[0]['profile']['ltc_state']);
    }
}
