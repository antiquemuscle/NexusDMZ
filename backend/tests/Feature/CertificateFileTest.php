<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Certificate;
use App\Support\Signature;
use Illuminate\Support\Facades\Storage;
use Illuminate\Testing\TestResponse;

/**
 * NexusLMS intent/37 R5 + R6 (user, 2026-12-15): the certificate notice
 * carries its details and the redacted copy's fingerprint; NexusLMS then
 * delivers the redacted copy, which the Sun keeps only when it is exactly
 * the file the notice described. The answer is NexusLMS's receipt.
 */
class CertificateFileTest extends IntakeTestCase
{
    private string $pdf;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->pdf = "%PDF-1.4\n% redacted certificate\n".str_repeat('x', 500);
    }

    private function notice(int $version, string $sha): void
    {
        $id = $this->register(301, 'Ann', 'Range', 'ann@example.com')->json('dmz_student_id');
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [[
            'id' => "c{$version}", 'type' => 'certificate.changed', 'occurred_at' => now()->subMinute()->toIso8601ZuluString(),
            'payload' => ['dmz_student_id' => $id, 'lms_user_id' => 301, 'lms_certificate_id' => 77, 'lms_enrollment_id' => 900,
                'number' => '0000000077', 'issued_at' => now()->toIso8601ZuluString(), 'version' => $version, 'certificate_name' => 'Range — H. Thomas',
                'course_code' => 'AEA-L3-RANGE', 'course_title' => 'Level III Range', 'completed_on' => now()->toDateString(),
                'instructor' => ['name' => 'Henry Thomas', 'licence' => 'A12345'], 'ean' => '0850012345678',
                'official_sha256' => str_repeat('a', 64),
                'redacted' => ['sha256' => $sha, 'size' => strlen($this->pdf), 'content_type' => 'application/pdf', 'fields_redacted' => ['ce_cert_name_with_ssn6']]],
        ]]])->assertOk();
    }

    private function deliver(int $version, string $bytes, int $id = 77): TestResponse
    {
        $path = "/v1/certificates/{$id}/file";
        $server = ['CONTENT_TYPE' => 'application/pdf', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CERTIFICATE_VERSION' => (string) $version];
        foreach (Signature::headers($this->keyId, $this->secret, 'PUT', $path, $bytes) as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('PUT', $path, [], [], [], $server, $bytes);
    }

    public function test_the_notice_keeps_the_details_and_the_matching_file_is_stored(): void
    {
        $sha = hash('sha256', $this->pdf);
        $this->notice(1, $sha);

        $c = Certificate::where('lms_certificate_id', 77)->sole();
        $this->assertSame('AEA-L3-RANGE', $c->course_code);
        $this->assertSame('0850012345678', $c->ean);
        $this->assertSame('A12345', $c->instructor['licence']);
        $this->assertSame(['ce_cert_name_with_ssn6'], $c->fields_redacted);

        $this->deliver(1, $this->pdf)->assertOk()->assertJson(['status' => 'stored', 'version' => 1, 'sha256' => $sha]);
        $c->refresh();
        $this->assertSame($this->pdf, Storage::disk('local')->get($c->file_path));
        $this->assertSame(1, $c->file_version);
        $this->assertNotNull($c->file_received_at);
        $this->assertTrue(AuditEntry::where('action', 'certificate_file_received')->exists());

        // Sent again (a lost answer): the same receipt, stored once.
        $this->deliver(1, $this->pdf)->assertOk()->assertJson(['status' => 'stored']);
        $this->assertSame(1, AuditEntry::where('action', 'certificate_file_received')->count());
    }

    public function test_a_file_that_is_not_the_one_described_is_refused(): void
    {
        // Before its notice.
        $this->deliver(1, $this->pdf)->assertStatus(409)->assertJson(['code' => 'notice_not_received']);

        $this->notice(2, hash('sha256', $this->pdf));
        $this->deliver(1, $this->pdf)->assertStatus(409)->assertJson(['code' => 'version_mismatch']);
        $this->deliver(2, $this->pdf.'tampered')->assertStatus(422)->assertJson(['code' => 'file_mismatch']);
        $this->assertNull(Certificate::where('lms_certificate_id', 77)->sole()->file_path);
    }

    public function test_an_unsigned_delivery_is_refused(): void
    {
        $this->notice(1, hash('sha256', $this->pdf));
        $this->call('PUT', '/v1/certificates/77/file', [], [], [], ['CONTENT_TYPE' => 'application/pdf', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CERTIFICATE_VERSION' => '1'], $this->pdf)->assertStatus(401);
    }
}
