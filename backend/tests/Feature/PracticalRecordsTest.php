<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\FieldClientKey;
use App\Models\FieldResult;
use App\Models\Instructor;
use App\Models\PracticalRecord;
use App\Models\PracticalUp;
use App\Models\Satellite;
use App\Models\SunKey;
use App\Services\Keys;
use App\Services\Purge;
use App\Services\Relay\SunPush;
use App\Support\Signature;
use App\Support\Totp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;

/**
 * Practical results for consoles and the field timeline (user, 2026-12-13):
 * the kiosk's activity list travels with a result; the instructor DMZ adds
 * its own steps; the Sun adds its own and pushes the result with its files
 * down to cluster satellites, where a LEXaiNOVA console reads it and
 * requests the TR-001 PDF (intent/32 decision 42: never from the Sun).
 * One test database plays every DMZ, as in InstructorDmzUpwardTest.
 */
class PracticalRecordsTest extends IntakeTestCase
{
    private string $totp = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private Satellite $dmz;

    private Satellite $cluster;

    private array $h = [];

    private string $dmzId;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->signed('PUT', '/v1/practical/enrollments', ['format_version' => '1', 'enrollments' => [[
            'lms_enrollment_id' => 501, 'code' => 'K7M4-9X2P-QR8D', 'status' => 'open',
            'student' => ['first_name' => 'Jordan', 'last_name' => 'Example'], 'course' => ['id' => 41, 'title' => 'Live Practicals'],
            'lessons' => [['lesson_id' => 9001, 'version' => 3, 'title' => 'Live-fire range', 'required_documents' => [], 'items' => [
                ['key' => 'b27_score', 'label' => 'B-27 score', 'kind' => 'score', 'max' => 250, 'pass_mark' => 175, 'required_to_pass' => true],
            ]]],
        ]]])->assertOk();
        // The same enrollment as the school's events give it (the console's scope follows it).
        $this->dmzId = $this->register(77, 'Jordan', 'Example', 'jordan@example.com')->json('dmz_student_id');
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [['id' => 'e1', 'type' => 'enrollment.created', 'occurred_at' => '2026-12-12T09:00:00Z',
            'payload' => ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 77, 'lms_enrollment_id' => 501, 'lms_course_id' => 41, 'course_title' => 'Live Practicals', 'status' => 'active']]]])->assertOk();

        $this->dmz = Satellite::create(['name' => 'kioskdmz', 'kind' => 'instructor', 'url' => 'https://kioskdmz.example', 'key_id' => 'sun_i', 'secret' => Crypt::encryptString(str_repeat('i', 48))]);
        SunKey::create(['key_id' => 'sun_i', 'secret' => Crypt::encryptString(str_repeat('i', 48))]);
        $this->cluster = Satellite::create(['name' => 'lonestardmz', 'url' => 'https://cluster.example', 'key_id' => 'sun_c', 'secret' => Crypt::encryptString(str_repeat('c', 48))]);
        SunKey::create(['key_id' => 'sun_c', 'secret' => Crypt::encryptString(str_repeat('c', 48))]);

        // The Sun's calls: to the instructor DMZ as an instructor DMZ, to the cluster satellite as itself.
        Http::fake(function (Request $r) {
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach ($r->headers() as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v[0];
            }
            $instructor = parse_url($r->url(), PHP_URL_HOST) === 'kioskdmz.example';
            config(['dmz.kind' => $instructor ? 'instructor' : 'cluster']);
            $res = $this->call($r->method(), parse_url($r->url(), PHP_URL_PATH), [], [], [], $server, $r->body());
            config(['dmz.kind' => 'cluster']);

            return Http::response($res->getContent(), $res->getStatusCode(), ['Content-Type' => $res->headers->get('Content-Type')]);
        });
    }

    private function signIn(): void
    {
        config(['dmz.kind' => 'instructor']);
        $i = Instructor::create(['name' => 'Sam Instructor', 'email' => 'sam@example.com', 'type' => 'internal', 'licence_no' => 'F123']);
        $i->forceFill(['password' => 'correct horse battery', 'totp_secret' => $this->totp, 'totp_confirmed_at' => now()])->save();
        $key = FieldClientKey::issue('aea_kiosk', 't')[1];
        $token = $this->withToken($key)->postJson('/v1/field/session', ['email' => 'sam@example.com', 'password' => 'correct horse battery', 'totp' => Totp::code($this->totp, Totp::step())])->json('session_token');
        $this->h = ['Authorization' => "Bearer {$key}", 'X-Field-Session' => $token];
    }

    private function send(array $activity): TestResponse
    {
        $claim = $this->withHeaders($this->h)->postJson('/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->json('package.claims.0.claim_id');

        return $this->withHeaders($this->h)->postJson('/v1/field/results', ['results' => [['result_id' => (string) Str::uuid(), 'claim_id' => $claim, 'lesson_id' => 9001, 'version' => 3,
            'kind' => 'attempt', 'assessed_at' => now()->subHour()->toIso8601String(), 'values' => ['b27_score' => 212], 'grade' => 'pass', 'activity' => $activity,
            'files' => [['file_ref' => 'tr001', 'document_type' => 'doc_76', 'filename' => 'TR-001.pdf', 'content_type' => 'application/pdf', 'size' => 8, 'sha256' => hash('sha256', 'pdfbytes')]]]]]);
    }

    private function asConsole(array $key, string $uri): TestResponse
    {
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($key[0], $key[1], 'GET', $uri, '') as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call('GET', $uri, [], [], [], $server, '');
    }

    private function console(string $name, array $scope): array
    {
        $console = Console::create(['name' => $name]);
        ConsoleScope::create(['console_id' => $console->id] + $scope);
        $issued = app(Keys::class)->issueConsole($console);

        return [$issued['key']->key_id, $issued['secret']];
    }

    public function test_the_kiosk_activity_is_checked_and_sensitive_details_are_refused(): void
    {
        $this->signIn();
        $this->send([['event' => 'student_checked_in', 'at' => '2026-12-13T08:01:00-06:00', 'detail' => ['dob' => '1990-01-01']]])
            ->assertUnprocessable()->assertJsonPath('errors', ['results.0.activity.0.detail.dob' => 'Not allowed: sensitive or personal data never goes to a DMZ.']);
        $this->send([['event' => 'Student Checked In', 'at' => 'yesterday']])->assertUnprocessable()->assertJsonStructure(['errors' => ['results.0.activity.0.event']]);
        $this->send([['event' => 'id_checked', 'at' => '2026-12-13T08:02:00Z', 'detail' => ['gps_lat' => 32.7]]])->assertUnprocessable();
        $this->assertSame(0, FieldResult::count());
    }

    public function test_a_result_reaches_a_console_with_its_pdf_and_timeline(): void
    {
        $this->signIn();
        $fileId = $this->send([
            ['event' => 'student_checked_in', 'at' => now()->subHours(3)->toIso8601String(), 'app' => 'aea_kiosk', 'detail' => ['station' => 'Lane 4']],
            ['event' => 'id_verified', 'at' => now()->subHours(3)->addMinutes(2)->toIso8601String(), 'detail' => ['method' => 'visual']],
            ['event' => 'target_photo_taken', 'at' => now()->subHours(2)->toIso8601String()],
        ])->assertCreated()->json('results.0.files_wanted.0.file_id');
        $r = FieldResult::sole();
        $this->assertSame('aea_kiosk', $r->client_kind);
        $this->assertCount(3, $r->activity);
        $this->call('PUT', "/v1/field/files/{$fileId}", [], [], [], ['HTTP_AUTHORIZATION' => $this->h['Authorization'], 'HTTP_X_FIELD_SESSION' => $this->h['X-Field-Session'], 'CONTENT_TYPE' => 'application/pdf', 'HTTP_ACCEPT' => 'application/json'], 'pdfbytes')
            ->assertOk();
        config(['dmz.kind' => 'cluster']);

        // Up to the Sun; NexusLMS's inbox carries the whole timeline.
        $this->assertNull(app(SunPush::class)->push($this->dmz)['error']);
        $item = $this->signed('GET', '/v1/practical/inbox')->assertOk()->json('items.0');
        $events = array_column($item['payload']['timeline'], 'event');
        foreach (['lesson_claimed', 'instructor_signed_in', 'student_checked_in', 'id_verified', 'target_photo_taken', 'assessed', 'result_received', 'file_received', 'filed', 'at_sun', 'files_at_sun'] as $e) {
            $this->assertContains($e, $events);
        }
        $this->assertSame('kiosk', collect($item['payload']['timeline'])->firstWhere('event', 'student_checked_in')['source']);
        $this->assertSame('aea_kiosk', collect($item['payload']['timeline'])->firstWhere('event', 'instructor_signed_in')['detail']['app']);

        // Down to the cluster satellite on the Sun's next push.
        $this->assertNull(app(SunPush::class)->push($this->cluster)['error']);
        $rec = PracticalRecord::sole();
        $this->assertSame('pass', $rec->grade);
        $this->assertNull($rec->status);

        // A console that sees the school: the list, the record, the PDF (audited).
        $lex = $this->console('LEXaiNOVA', ['school_id' => $this->school->id]);
        $list = $this->asConsole($lex, '/v1/console/practical-results')->assertOk()->json('data');
        $this->assertCount(1, $list);
        $this->assertSame($this->dmzId, $list[0]['dmz_student_id']);
        $this->assertSame('Live-fire range', $list[0]['lesson']['title']);
        $one = $this->asConsole($lex, "/v1/console/practical-results/{$rec->uid}")->assertOk()->json('data');
        $this->assertSame(212, $one['values']['b27_score']);
        $this->assertContains('student_checked_in', array_column($one['timeline'], 'event'));
        $this->assertSame('pdfbytes', $this->asConsole($lex, $one['files'][0]['download'])->assertOk()->getContent());
        $this->assertSame(1, AuditEntry::where('action', 'console_practical_file')->count());

        // Another school's console sees nothing.
        [$other] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'Other School');
        $theirs = $this->console('Other', ['school_id' => $other->id]);
        $this->asConsole($theirs, '/v1/console/practical-results')->assertOk()->assertJsonCount(0, 'data');
        $this->asConsole($theirs, $one['files'][0]['download'])->assertNotFound();

        // NexusLMS answers: the satellite gets the answer on the next push.
        $this->signed('POST', '/v1/practical/inbox/answers', ['format_version' => '1', 'answers' => [
            ['uid' => $item['uid'], 'status' => 'recorded', 'outcome' => 'passed', 'recorded_at' => now()->toIso8601String()],
        ]])->assertOk();
        app(SunPush::class)->push($this->cluster->fresh());
        $this->assertSame('recorded', $rec->fresh()->status);
        $this->assertSame('passed', $rec->fresh()->outcome);
        $this->assertContains('answered_by_nexuslms', array_column($this->asConsole($lex, "/v1/console/practical-results/{$rec->uid}")->json('data.timeline'), 'event'));

        // A purge takes the records and files with it, on the satellite and the Sun.
        $path = $rec->files()->value('path');
        app(Purge::class)->person($this->dmzId, 'test');
        $this->assertSame(0, PracticalRecord::count());
        $this->assertSame(0, PracticalUp::where('lms_enrollment_id', 501)->count());
        Storage::disk('local')->assertMissing($path);
    }
}
