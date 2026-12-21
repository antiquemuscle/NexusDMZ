<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Certificate;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\Satellite;
use App\Models\SunKey;
use App\Services\Keys;
use App\Services\Relay\SunPush;
use App\Support\Signature;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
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

    /** R7: pushed to the cluster satellite with the certificate; a console that sees the enrollment downloads it (one database plays both DMZs). */
    public function test_the_redacted_copy_reaches_a_console_that_sees_the_enrollment(): void
    {
        $sha = hash('sha256', $this->pdf);
        $this->notice(1, $sha);
        $dmzId = Certificate::where('lms_certificate_id', 77)->sole()->person_id;
        $student = \App\Models\Person::find($dmzId)->dmz_id;
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [['id' => 'en900', 'type' => 'enrollment.created', 'occurred_at' => now()->subHour()->toIso8601ZuluString(),
            'payload' => ['dmz_student_id' => $student, 'lms_user_id' => 301, 'lms_enrollment_id' => 900, 'lms_course_id' => 5, 'course_code' => 'AEA-L3-RANGE', 'course_title' => 'Level III Range', 'status' => 'completed']]]])->assertOk();
        $this->deliver(1, $this->pdf)->assertOk();
        $this->assertNotNull(Certificate::where('lms_certificate_id', 77)->sole()->file_push_seq);

        $cluster = Satellite::create(['name' => 'lonestardmz', 'url' => 'https://cluster.example', 'key_id' => 'sun_c', 'secret' => Crypt::encryptString(str_repeat('c', 48))]);
        SunKey::create(['key_id' => 'sun_c', 'secret' => Crypt::encryptString(str_repeat('c', 48))]);
        $kinds = [];
        Http::fake(function (Request $r) use (&$kinds) {
            $kinds = array_merge($kinds, array_column(json_decode($r->body(), true)['items'] ?? [], 'kind'));
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach ($r->headers() as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v[0];
            }
            $res = $this->call($r->method(), parse_url($r->url(), PHP_URL_PATH), [], [], [], $server, $r->body());

            return Http::response($res->getContent(), $res->getStatusCode(), ['Content-Type' => $res->headers->get('Content-Type')]);
        });
        $this->assertNull(app(SunPush::class)->push($cluster)['error']);
        $this->assertContains('certificate_file', $kinds);
        $this->assertGreaterThan(0, $cluster->fresh()->certificate_file_cursor);

        $console = Console::create(['name' => 'LEXaiNOVA']);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $get = function (string $uri) use ($issued) {
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach (Signature::headers($issued['key']->key_id, $issued['secret'], 'GET', $uri, '') as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
            }

            return $this->call('GET', $uri, [], [], [], $server, '');
        };
        $cert = $get("/v1/console/students/{$student}")->assertOk()->json('data.enrollments.0.certificates.0');
        $this->assertSame('A12345', $cert['instructor']['licence']);
        $this->assertSame('0850012345678', $cert['ean']);
        $this->assertSame($sha, $cert['redacted_copy']['sha256']);
        $this->assertSame($this->pdf, $get($cert['redacted_copy']['download'])->assertOk()->getContent());
        $this->assertTrue(AuditEntry::where('action', 'certificate_file_served')->exists());

        // A console for another school sees none of it.
        [$other] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'Other School');
        $theirs = Console::create(['name' => 'Other']);
        ConsoleScope::create(['console_id' => $theirs->id, 'school_id' => $other->id]);
        $k = app(Keys::class)->issueConsole($theirs);
        $uri = $cert['redacted_copy']['download'];
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($k['key']->key_id, $k['secret'], 'GET', $uri, '') as $h => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $h))] = $v;
        }
        $this->call('GET', $uri, [], [], [], $server, '')->assertNotFound();
    }

    /** On a satellite the file can come before its notice is projected: the row is made, then filled in; a bad file is refused. */
    public function test_a_satellite_keeps_a_file_that_arrives_before_its_notice(): void
    {
        $student = $this->register(302, 'Bo', 'Field', 'bo@example.com')->json('dmz_student_id');
        $item = ['kind' => 'certificate_file', 'school' => ['uid' => $this->school->uid], 'dmz_student_id' => $student, 'lms_certificate_id' => 88, 'lms_enrollment_id' => 901,
            'version' => 1, 'size' => strlen($this->pdf), 'sha256' => hash('sha256', $this->pdf), 'content_b64' => base64_encode($this->pdf)];

        \App\Services\Relay\CertificateFiles::fromSun($item, $this->school);
        $c = Certificate::where('lms_certificate_id', 88)->sole();
        $this->assertSame($this->pdf, Storage::disk('local')->get($c->file_path));
        $this->assertNull($c->version); // the notice fills it in

        $this->expectException(\RuntimeException::class);
        \App\Services\Relay\CertificateFiles::fromSun(['content_b64' => base64_encode('other')] + $item, $this->school);
    }

    public function test_a_purge_deletes_the_students_redacted_copies(): void
    {
        $this->notice(1, hash('sha256', $this->pdf));
        $this->deliver(1, $this->pdf)->assertOk();
        $c = Certificate::where('lms_certificate_id', 77)->sole();
        $path = $c->file_path;
        $this->assertTrue(Storage::disk('local')->exists($path));

        app(\App\Services\Purge::class)->person(\App\Models\Person::findOrFail($c->person_id)->dmz_id, 'test');

        $this->assertFalse(Storage::disk('local')->exists($path));
        $this->assertSame(0, Certificate::count());
    }

    public function test_a_withdrawn_certificate_is_deleted_with_its_redacted_copy(): void
    {
        $sha = hash('sha256', $this->pdf);
        $this->notice(1, $sha);
        $this->deliver(1, $this->pdf)->assertOk();
        $path = Certificate::where('lms_certificate_id', 77)->sole()->file_path;
        Storage::disk('local')->assertExists($path);

        $id = \DB::table('people')->where('id', Certificate::where('lms_certificate_id', 77)->sole()->person_id)->value('dmz_id');
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [[
            'id' => 'w1', 'type' => 'certificate.withdrawn', 'occurred_at' => now()->toIso8601ZuluString(),
            'payload' => ['dmz_student_id' => $id, 'lms_user_id' => 301, 'lms_certificate_id' => 77, 'lms_enrollment_id' => 900],
        ]]])->assertOk();

        $this->assertFalse(Certificate::where('lms_certificate_id', 77)->exists());
        Storage::disk('local')->assertMissing($path);
        $this->assertTrue(AuditEntry::where('action', 'certificate_withdrawn')->exists());
    }

    public function test_an_unsigned_delivery_is_refused(): void
    {
        $this->notice(1, hash('sha256', $this->pdf));
        $this->call('PUT', '/v1/certificates/77/file', [], [], [], ['CONTENT_TYPE' => 'application/pdf', 'HTTP_ACCEPT' => 'application/json', 'HTTP_X_CERTIFICATE_VERSION' => '1'], $this->pdf)->assertStatus(401);
    }
}
