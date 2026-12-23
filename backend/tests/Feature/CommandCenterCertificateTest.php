<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\InboxItem;
use App\Models\Report;
use App\Services\Keys;
use App\Support\Signature;
use Illuminate\Testing\TestResponse;

/**
 * NexusLMS intent/50 (2026-12-23): the Command Center uploads a certificate
 * the instructor issued, for a NexusLMS enrollment. It is checked here (EAN,
 * PDF, SHA-256), relayed to NexusLMS with its files encrypted, answered
 * attached or refused, and the files are gone from the DMZ once NexusLMS
 * has them.
 */
class CommandCenterCertificateTest extends IntakeTestCase
{
    private array $key;

    private string $student;

    private string $pdf = "%PDF-1.7\nofficial certificate with identifiers\n%%EOF";

    private string $redacted = "%PDF-1.7\nredacted copy\n%%EOF";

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

    private function upload(array $body = [], int $enrollment = 2001): TestResponse
    {
        return $this->asConsole('POST', "/v1/console/enrollments/{$enrollment}/certificates?as=ops@example.test", $body + [
            'format_version' => '1', 'issuance_serial' => 'CERT-20261223-F31084201-A9C2E1', 'ean' => 'LNS-20261218-AB12',
            'dmz_student_id' => $this->student, 'course_sku' => 'AEA-L2', 'completion_date' => '12/21/2026',
            'filename' => 'Student_Cert_AEA-L2_20261221.pdf', 'content_type' => 'application/pdf',
            'sha256' => hash('sha256', $this->pdf), 'pdf_base64' => base64_encode($this->pdf),
            'redacted_sha256' => hash('sha256', $this->redacted), 'redacted_pdf_base64' => base64_encode($this->redacted),
            'supersedes' => null,
        ]);
    }

    public function test_an_upload_reaches_nexuslms_and_its_answer_comes_back(): void
    {
        $data = $this->upload()->assertStatus(202)->json('data');
        $this->assertMatchesRegularExpression('/^enr_/', $data['receipt']);
        $this->assertSame(['certificate_upload', 'CERT-20261223-F31084201-A9C2E1', hash('sha256', $this->pdf)],
            [$data['lines'][0]['type'], $data['lines'][0]['issuance_serial'], $data['lines'][0]['sha256']]);
        $this->assertSame($data['receipt'], $this->upload()->assertStatus(202)->json('data.receipt'), 'the same serial and files: the same receipt');
        $this->upload(['sha256' => hash('sha256', 'x'), 'pdf_base64' => base64_encode('%PDF-x')])->assertStatus(422)->assertJsonPath('error', 'sha256_mismatch');
        $this->assertSame(1, EnrollmentRequest::count());

        // The request holds no files once the Sun's inbox has them; its lines never do.
        $request = EnrollmentRequest::sole();
        $this->assertNull($request->sensitive);
        $this->assertStringNotContainsString(base64_encode($this->pdf), json_encode($request->lines));
        $this->assertStringNotContainsString(base64_encode($this->pdf), InboxItem::sole()->getRawOriginal('sensitive'), 'encrypted at rest');

        $item = $this->signed('GET', '/v1/inbox')->assertOk()->json('items.0');
        $line = $item['lines'][0];
        $this->assertSame([2001, 61, 'LNS-20261218-AB12'], [$line['lms_enrollment_id'], $line['lms_user_id'], $line['ean']]);
        $this->assertSame([$this->pdf, $this->redacted], [base64_decode($line['profile']['pdf_base64']), base64_decode($line['profile']['redacted_pdf_base64'])]);

        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'],
            'lines' => [['index' => 0, 'status' => 'attached', 'lms_certificate_id' => 77, 'version' => 1]]]]])->assertOk();
        $this->assertNull(InboxItem::sole()->sensitive, 'the files are deleted once NexusLMS has them');
        $read = $this->asConsole('GET', "/v1/console/student-requests/{$data['receipt']}?as=ops@example.test")->assertOk()->json('data');
        $this->assertSame(['completed', 'attached', 77], [$read['status'], $read['lines'][0]['result']['status'], $read['lines'][0]['result']['lms_certificate_id']]);
        $this->assertTrue(AuditEntry::where('action', 'certificate_upload_sent')->exists());
    }

    public function test_the_upload_is_checked_before_it_travels(): void
    {
        $this->asConsole('POST', '/v1/console/enrollments/2001/certificates', ['format_version' => '1'])->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->upload([], 9999)->assertNotFound();
        $this->upload(['ean' => 'LNS-OTHER'])->assertStatus(422)->assertJsonPath('error', 'ean_mismatch');
        $this->upload(['dmz_student_id' => 'dmz_someone_else'])->assertStatus(422)->assertJsonPath('error', 'student_mismatch');
        $this->upload(['pdf_base64' => base64_encode('<html>'), 'sha256' => hash('sha256', '<html>')])->assertStatus(422)->assertJsonPath('error', 'not_a_pdf');
        $this->upload(['redacted_pdf_base64' => '***'])->assertStatus(422)->assertJsonPath('error', 'invalid_base64');
        $this->upload(['filename' => '../etc/passwd'])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->upload(['supersedes' => 'CERT-20261223-F31084201-A9C2E1'])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $big = '%PDF-'.str_repeat('a', 5 * 1024 * 1024);
        $this->upload(['pdf_base64' => base64_encode($big), 'sha256' => hash('sha256', $big)])->assertStatus(413);
        $this->assertSame(0, EnrollmentRequest::count());
    }

    public function test_a_refusal_comes_back_to_the_console_and_raises_no_enrollment_report(): void
    {
        $receipt = $this->upload()->json('data.receipt');
        $item = $this->signed('GET', '/v1/inbox')->json('items.0');
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'],
            'lines' => [['index' => 0, 'status' => 'refused', 'message' => 'This serial was already attached with a different file.']]]]])->assertOk();
        $read = $this->asConsole('GET', "/v1/console/student-requests/{$receipt}?as=ops@example.test")->json('data');
        $this->assertSame(['refused', 'This serial was already attached with a different file.'], [$read['lines'][0]['result']['status'], $read['lines'][0]['result']['message']]);
        $this->assertSame(0, Report::where('kind', 'refused_enrollment')->count());
    }
}
