<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\InboxItem;
use App\Models\SchoolStudent;
use App\Services\ConsoleCertificateFields;
use App\Services\Enroll\RequestUpdate;
use App\Services\Keys;
use App\Support\Signature;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Henry's request (user 2026-12-26): the Command Center asks for a
 * completed enrollment's certificate fields; NexusLMS releases them or
 * blocks them on the profile check; the values are kept encrypted, never
 * in the results, read once, and gone after five minutes. Profile check
 * flags come with the student's profile; a console asks for a correction.
 */
class CertificateFieldsTest extends IntakeTestCase
{
    private array $key;

    private string $student;

    private array $fields = ['legal_first_name' => 'Melanie', 'legal_middle_name' => 'Elizabeth', 'legal_last_name' => 'Giron', 'legal_suffix' => '',
        'ssn_last4' => '1234', 'dl_number' => '12345678', 'dl_state' => 'TX'];

    protected function setUp(): void
    {
        parent::setUp();
        $console = Console::create(['name' => 'LEXaiNOVA', 'students' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'ops@example.test', 'companies' => null, 'see_questions' => false, 'students' => true]);
        $this->student = $this->register(61, 'Cert', 'Student', 'cert.student@example.test')->assertOk()->json('dmz_student_id');
        $at = now()->subDay()->toIso8601String();
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            ['id' => 'c1', 'type' => 'enrollment.created', 'occurred_at' => $at, 'payload' => ['dmz_student_id' => $this->student, 'lms_user_id' => 61,
                'lms_enrollment_id' => 2001, 'lms_course_id' => 2, 'course_code' => 'AEA-L2-EN', 'company_id' => 'LNS', 'ean' => 'LNS-20261218-AB12', 'status' => 'completed']],
            ['id' => 'c2', 'type' => 'enrollment.created', 'occurred_at' => $at, 'payload' => ['dmz_student_id' => $this->student, 'lms_user_id' => 61,
                'lms_enrollment_id' => 2002, 'lms_course_id' => 3, 'course_code' => 'AEA-OC', 'company_id' => 'LNS', 'ean' => 'LNS-20261218-AB12', 'status' => 'in_progress']],
        ]])->assertOk();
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

    private function ask(array $body = [], int $enrollment = 2001): TestResponse
    {
        return $this->asConsole('POST', "/v1/console/enrollments/{$enrollment}/certificate-fields?as=ops@example.test", $body + [
            'format_version' => '1', 'school' => $this->school->uid, 'issuance_serial' => 'CERT-20261225-F31084201-A9C2E1',
            'course_sku' => 'AEA-L2', 'requested_fields' => ['legal_name', 'ssn_last4', 'dl_number', 'dl_state'],
        ]);
    }

    private function pickup(string $receipt): array
    {
        return $this->asConsole('GET', "/v1/console/certificate-fields/{$receipt}?as=ops@example.test")->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
    }

    private function answer(array $line): void
    {
        $item = $this->signed('GET', '/v1/inbox')->assertOk()->json('items.0');
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'], 'lines' => [['index' => 0] + $line]]]])->assertOk();
    }

    public function test_the_fields_are_released_once_and_never_kept_in_the_results(): void
    {
        $receipt = $this->ask()->assertStatus(202)->json('data.receipt');
        $this->assertMatchesRegularExpression('/^cf_[0-9a-z]{26}$/', $receipt);
        $this->assertSame('pending', $this->pickup($receipt)['status']);

        $line = $this->signed('GET', '/v1/inbox')->json('items.0.lines.0');
        $this->assertSame(['certificate_fields', 2001, 61, 'AEA-L2', ['legal_name', 'ssn_last4', 'dl_number', 'dl_state']],
            [$line['type'], $line['lms_enrollment_id'], $line['lms_user_id'], $line['course_sku'], $line['requested_fields']]);

        $this->answer(['status' => 'ready', 'course_sku' => 'AEA-L2', 'profile_qc_ok' => true, 'profile_qc_flags' => [], 'fields_released' => array_keys($this->fields), 'fields' => $this->fields]);

        // Kept encrypted on the request, never in its results or the inbox's.
        $request = EnrollmentRequest::sole();
        $this->assertStringNotContainsString('12345678', json_encode($request->results).json_encode(InboxItem::sole()->result));
        $this->assertStringNotContainsString('12345678', (string) $request->getRawOriginal('released'));
        $this->assertNull(InboxItem::sole()->released, 'the Sun keeps them with the request, once');

        $data = $this->pickup($receipt);
        $this->assertSame(['ready', 'ready', true, $this->fields], [$data['status'], $data['result']['status'], $data['result']['profile_qc_ok'], $data['result']['fields']]);
        $this->assertNull(EnrollmentRequest::sole()->released, 'deleted as it was read');
        $again = $this->pickup($receipt);
        $this->assertSame('picked_up', $again['status']);
        $this->assertArrayNotHasKey('fields', $again['result']);
        $this->assertSame(['legal_first_name', 'legal_middle_name', 'legal_last_name', 'legal_suffix', 'ssn_last4', 'dl_number', 'dl_state'],
            AuditEntry::where('action', 'certificate_fields_picked_up')->sole()->details['fields']);
        $this->assertStringNotContainsString('12345678', AuditEntry::all()->toJson());

        // The student-requests read gives the same answer.
        $this->assertSame('picked_up', $this->asConsole('GET', "/v1/console/student-requests/{$receipt}?as=ops@example.test")->assertOk()->json('data.status'));
    }

    public function test_unread_fields_are_deleted_after_five_minutes(): void
    {
        $receipt = $this->ask()->json('data.receipt');
        $this->answer(['status' => 'ready', 'fields' => $this->fields]);
        $this->travel(6)->minutes();
        ConsoleCertificateFields::expire();
        $this->assertNull(EnrollmentRequest::sole()->released);
        $data = $this->pickup($receipt);
        $this->assertSame('expired', $data['status']);
        $this->assertArrayNotHasKey('fields', $data['result']);
    }

    public function test_a_blocked_profile_and_a_refusal_come_back_without_values(): void
    {
        $receipt = $this->ask()->json('data.receipt');
        $this->answer(['status' => 'blocked_profile_qc', 'profile_qc_ok' => false, 'profile_qc_flags' => ['digits_in_middle_name'], 'fields' => ['dl_number' => 'x']]);
        $data = $this->pickup($receipt);
        $this->assertSame(['blocked_profile_qc', false, ['digits_in_middle_name']], [$data['status'], $data['result']['profile_qc_ok'], $data['result']['profile_qc_flags']]);
        $this->assertNull(EnrollmentRequest::sole()->released, 'only a ready answer releases anything');

        $second = $this->ask(['issuance_serial' => 'CERT-20261225-SECOND'])->json('data.receipt');
        $this->assertNotSame($receipt, $second, 'every ask is its own fetch');
        $this->answer(['status' => 'refused', 'code' => 'fields_not_allowed', 'message' => 'AEA-L2 certificates don\'t release: dob.']);
        $this->assertSame(['refused', 'fields_not_allowed'], [$this->pickup($second)['status'], $this->pickup($second)['result']['code']]);
    }

    public function test_the_request_is_checked_before_it_travels(): void
    {
        $this->asConsole('POST', '/v1/console/enrollments/2001/certificate-fields', ['format_version' => '1', 'issuance_serial' => 'CERT-1234567'])
            ->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->ask([], 2002)->assertStatus(409)->assertJsonPath('error', 'not_completed');
        $this->ask([], 9999)->assertNotFound();
        $this->ask(['requested_fields' => ['ssn']])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->assertSame(0, EnrollmentRequest::count());
        $this->asConsole('GET', '/v1/console/certificate-fields/cf_'.Str::lower((string) Str::ulid()).'?as=ops@example.test')->assertNotFound();
    }

    public function test_released_values_travel_to_a_satellite_once(): void
    {
        // A request written on a satellite: the Sun's update carries the values, the satellite keeps them once.
        $request = EnrollmentRequest::create(['receipt' => 'cf_'.Str::lower((string) Str::ulid()), 'kind' => 'certificate_fields', 'status' => 'collected',
            'idempotency_key' => 'k', 'body_hash' => 'h', 'order_id' => 'CERT-SAT', 'source' => 'console', 'lines' => [['index' => 0, 'type' => 'certificate_fields']], 'results' => []]);
        RequestUpdate::apply(['receipt' => $request->receipt, 'status' => 'completed', 'lines' => [['index' => 0, 'status' => 'ready']], 'released' => ['0' => $this->fields]]);
        $this->assertSame(['0' => $this->fields], $request->fresh()->releasedValues());
        $request->fresh()->forceFill(['released' => null, 'released_end' => 'picked_up'])->save();
        RequestUpdate::apply(['receipt' => $request->receipt, 'status' => 'completed', 'lines' => [['index' => 0, 'status' => 'ready']], 'released' => ['0' => $this->fields]]);
        $this->assertNull($request->fresh()->released, 'an update sent again does not bring them back');
    }

    public function test_profile_check_flags_reach_the_console_and_a_correction_travels(): void
    {
        $this->signed('PUT', '/v1/students/profile', ['format_version' => '1', 'lms_user_id' => 61, 'dmz_student_id' => $this->student, 'values' => [],
            'qc' => ['status' => 'needs_correction', 'flags' => ['digits_in_middle_name', 'invalid_dob'], 'warnings' => []]])->assertOk();
        $login = SchoolStudent::where('lms_user_id', 61)->sole();
        $this->assertSame(['needs_correction', ['digits_in_middle_name', 'invalid_dob']], [$login->profile_qc_status, $login->profile_qc_flags]);
        $this->signed('PUT', '/v1/students/profile', ['format_version' => '1', 'lms_user_id' => 61, 'values' => [], 'qc' => ['status' => 'bad', 'flags' => []]])->assertStatus(422);

        $student = $this->asConsole('GET', "/v1/console/students/{$this->student}?as=ops@example.test")->assertOk()->json('data');
        $this->assertSame(['needs_correction', ['digits_in_middle_name', 'invalid_dob']], [$student['logins'][0]['profile_qc_status'], $student['logins'][0]['profile_qc_flags']]);
        $this->assertSame('needs_correction', $student['enrollments'][0]['profile_qc_status']);
        $this->assertSame(['digits_in_middle_name', 'invalid_dob'], $this->asConsole('GET', '/v1/console/enrollments?as=ops@example.test')->json('data.0.profile_qc_flags'));

        $data = $this->asConsole('POST', "/v1/console/students/{$this->student}/request-profile-correction?as=ops@example.test", ['format_version' => '1', 'note' => 'Check the spelling of your first name.'])
            ->assertStatus(202)->json('data');
        $this->assertSame(['profile_correction', 61, 'Check the spelling of your first name.'], [$data['lines'][0]['type'], $data['lines'][0]['lms_user_id'], $data['lines'][0]['note']]);
        $this->answer(['status' => 'correction_requested', 'lms_user_id' => 61, 'profile_qc_flags' => ['correction_requested'], 'emailed' => true]);
        $read = $this->asConsole('GET', "/v1/console/student-requests/{$data['receipt']}?as=ops@example.test")->json('data');
        $this->assertSame(['completed', 'correction_requested'], [$read['status'], $read['lines'][0]['result']['status']]);
        $this->assertTrue(AuditEntry::where('action', 'profile_correction_sent')->exists());
    }
}
