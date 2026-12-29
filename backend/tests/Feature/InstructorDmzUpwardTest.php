<?php

namespace Tests\Feature;

use App\Models\FieldClientKey;
use App\Models\FieldFile;
use App\Models\FieldResult;
use App\Models\Instructor;
use App\Models\PracticalFile;
use App\Models\PracticalUp;
use App\Models\Satellite;
use App\Models\SunKey;
use App\Services\Relay\PracticalRelay;
use App\Services\Relay\SunPush;
use App\Support\Totp;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Instructor DMZ stage 6: results go up to the Sun on the answers to its
 * pushes, files by notice then request; NexusLMS collects them from the Sun
 * and its answer rides back down. Sun and instructor DMZ share one test
 * database (their tables don't overlap; practical enrollments are the same
 * rows on both), and the Sun's calls are routed into this app with the
 * instructor kind switched on for the length of each call.
 */
class InstructorDmzUpwardTest extends IntakeTestCase
{
    private string $totp = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private Satellite $dmz;

    private array $calls = [];

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        $this->signed('PUT', '/v1/practical/enrollments', ['format_version' => '1', 'enrollments' => [[
            'lms_enrollment_id' => 501, 'code' => 'K7M4-9X2P-QR8D', 'status' => 'open', 'customer_id' => 'cust-41',
            'student' => ['first_name' => 'Jordan', 'last_name' => 'Example'], 'course' => ['id' => 41, 'title' => 'Live Practicals'],
            'lessons' => [['lesson_id' => 9001, 'version' => 3, 'title' => 'Range', 'required_documents' => ['release_rel_001'], 'items' => [
                ['key' => 'b27_score', 'label' => 'B-27 score', 'kind' => 'score', 'max' => 250, 'pass_mark' => 175, 'required_to_pass' => true],
            ]]],
        ]]])->assertOk();
        $this->dmz = Satellite::create(['name' => 'instructordmz', 'kind' => 'instructor', 'url' => 'https://instructordmz.example', 'key_id' => 'sun_i', 'secret' => Crypt::encryptString(str_repeat('i', 48))]);
        SunKey::create(['key_id' => 'sun_i', 'secret' => Crypt::encryptString(str_repeat('i', 48))]);

        // The Sun's calls to the instructor DMZ, handled by this app as an instructor DMZ.
        Http::fake(function (Request $r) {
            $this->calls[] = $r->method().' '.parse_url($r->url(), PHP_URL_PATH);
            $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
            foreach ($r->headers() as $k => $v) {
                $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v[0];
            }
            config(['dmz.kind' => 'instructor']);
            $res = $this->call($r->method(), parse_url($r->url(), PHP_URL_PATH), [], [], [], $server, $r->body());
            config(['dmz.kind' => 'cluster']);

            return Http::response($res->getContent(), $res->getStatusCode(), ['Content-Type' => $res->headers->get('Content-Type')]);
        });
    }

    /** On the instructor DMZ: a result graded pass, with a release that arrives. */
    private function fieldResult(): string
    {
        config(['dmz.kind' => 'instructor']);
        $i = Instructor::create(['name' => 'Sam Instructor', 'email' => 'sam@example.com', 'type' => 'internal', 'licence_no' => 'F123', 'ltc_licence_no' => 'L456']);
        $i->forceFill(['password' => 'correct horse battery', 'totp_secret' => $this->totp, 'totp_confirmed_at' => now()])->save();
        $key = FieldClientKey::issue('aea_kiosk', 't')[1];
        $token = $this->withToken($key)->postJson('/v1/field/session', ['email' => 'sam@example.com', 'password' => 'correct horse battery', 'totp' => Totp::code($this->totp, Totp::step())])->json('session_token');
        $h = ['Authorization' => "Bearer {$key}", 'X-Field-Session' => $token];
        $claim = $this->withHeaders($h)->postJson('/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->json('package.claims.0.claim_id');
        $resultId = (string) Str::uuid();
        $fileId = $this->withHeaders($h)->postJson('/v1/field/results', ['results' => [['result_id' => $resultId, 'claim_id' => $claim, 'lesson_id' => 9001, 'version' => 3,
            'kind' => 'attempt', 'assessed_at' => now()->subHour()->toIso8601String(), 'values' => ['b27_score' => 212], 'grade' => 'pass',
            'files' => [['file_ref' => 'rel', 'document_type' => 'release_rel_001', 'filename' => 'r.pdf', 'content_type' => 'application/pdf', 'size' => 8, 'sha256' => hash('sha256', 'pdfbytes')]]]]])
            ->assertCreated()->json('results.0.files_wanted.0.file_id');
        $this->call('PUT', "/v1/field/files/{$fileId}", [], [], [], ['HTTP_AUTHORIZATION' => "Bearer {$key}", 'HTTP_X_FIELD_SESSION' => $token, 'CONTENT_TYPE' => 'application/pdf', 'HTTP_ACCEPT' => 'application/json'], 'pdfbytes')
            ->assertOk()->assertJsonPath('result_status', 'filed');
        config(['dmz.kind' => 'cluster']);

        return $resultId;
    }

    public function test_a_result_goes_up_to_nexuslms_and_its_answer_comes_back_down(): void
    {
        $resultId = $this->fieldResult();
        Storage::disk('local')->assertExists('field-files/'.FieldResult::where('uid', $resultId)->sole()->files()->value('uid'));

        // The Sun pushes; the answer hands the result up; the Sun fetches the file, then acknowledges.
        $this->assertNull(app(SunPush::class)->push($this->dmz)['error']);
        $up = PracticalUp::sole();
        $this->assertSame('result', $up->kind);
        $this->assertTrue($up->files_complete);
        $this->assertNotNull($up->acked_at);
        $this->assertContains('GET /v1/sun/files/'.$up->files()->value('file_id'), $this->calls);
        $r = FieldResult::where('uid', $resultId)->sole();
        $this->assertSame('at_sun', $r->status);
        $this->assertNotNull($r->files()->value('sun_confirmed_at'));
        Storage::disk('local')->assertMissing('field-files/'.$r->files()->value('uid')); // the instructor DMZ's copy is gone
        Storage::disk('local')->assertExists(PracticalFile::sole()->path);                // the Sun keeps it

        // NexusLMS collects it and the file, and answers.
        $item = $this->signed('GET', '/v1/practical/inbox')->assertOk()->assertJsonCount(1, 'items')->json('items.0');
        $this->assertSame(501, $item['lms_enrollment_id']);
        $this->assertSame('pass', $item['payload']['grade']);
        $this->assertSame('Sam Instructor', $item['payload']['instructor']['name']);
        $this->assertSame(['F123', 'L456'], [$item['payload']['instructor']['licence'], $item['payload']['instructor']['ltc_licence']], 'both licences reach the Sun (user 2026-12-29)');
        $this->assertSame('pdfbytes', $this->signed('GET', $item['payload']['files'][0]['download'])->assertOk()->getContent());
        [, $otherKey, $otherSecret] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'Other School');
        $this->signed('GET', '/v1/practical/inbox', [], $otherKey, $otherSecret)->assertJsonCount(0, 'items');
        $this->signed('GET', $item['payload']['files'][0]['download'], [], $otherKey, $otherSecret)->assertNotFound();
        $this->signed('POST', '/v1/practical/inbox/answers', ['format_version' => '1', 'answers' => [['uid' => $item['uid'], 'status' => 'recorded']]])->assertUnprocessable(); // recorded needs the outcome
        $this->signed('POST', '/v1/practical/inbox/answers', ['format_version' => '1', 'answers' => [
            ['uid' => $item['uid'], 'status' => 'recorded', 'outcome' => 'passed', 'recorded_at' => now()->toIso8601String(), 'certificate_issued' => true],
            ['uid' => 'up_nope', 'status' => 'received'],
        ]])->assertOk()->assertJsonPath('accepted', 1)->assertJsonPath('unknown', ['up_nope']);
        $this->signed('GET', '/v1/practical/inbox')->assertJsonCount(0, 'items');

        // The next push carries the answer down.
        app(SunPush::class)->push($this->dmz->fresh());
        $r->refresh();
        $this->assertSame('recorded', $r->status);
        $this->assertSame('passed', $r->outcome);
        $this->assertTrue($r->certificate_issued);
        $this->assertNotNull(PracticalUp::sole()->answer_sent_at);

        // Nothing waiting: one quiet call per cycle.
        $this->calls = [];
        app(SunPush::class)->push($this->dmz->fresh());
        $this->assertSame(['POST /v1/sun/batch'], $this->calls);
    }

    public function test_a_file_that_fails_its_check_is_fetched_again_and_nothing_is_acknowledged_until_then(): void
    {
        $this->fieldResult();
        // The file is changed on disk at the instructor DMZ: the Sun's SHA-256 check fails.
        $path = FieldFile::sole()->path;
        Storage::disk('local')->put($path, 'tampered');
        app(SunPush::class)->push($this->dmz);
        $up = PracticalUp::sole();
        $this->assertFalse($up->files_complete);
        $this->assertNull($up->acked_at);
        $this->signed('GET', '/v1/practical/inbox')->assertJsonCount(0, 'items');
        $this->assertSame('filed', FieldResult::sole()->status);

        Storage::disk('local')->put($path, 'pdfbytes');
        $this->travel(2)->minutes();
        app(SunPush::class)->push($this->dmz->fresh());
        $this->assertTrue($up->fresh()->files_complete);
        $this->assertSame('at_sun', FieldResult::sole()->status);
    }

    public function test_the_sun_refuses_results_for_enrollments_it_never_sent(): void
    {
        app(PracticalRelay::class)->collect($this->dmz, [['uid' => 'up_x', 'kind' => 'result', 'school_uid' => '01abcdefghjkmnpqrstvwxyz09', 'lms_enrollment_id' => 77,
            'payload' => ['result_id' => (string) Str::uuid(), 'files' => [['file_id' => 'fil_x', 'document_type' => 'x', 'filename' => 'x', 'content_type' => 'application/pdf', 'size' => 1, 'sha256' => str_repeat('a', 64)]]]]]);
        $up = PracticalUp::sole();
        $this->assertSame('refused', $up->answer['status']);
        $this->assertSame(0, PracticalFile::count());
        $this->assertSame('refused', app(PracticalRelay::class)->answersFor($this->dmz)[0]['status']);
        $this->signed('GET', '/v1/practical/inbox')->assertJsonCount(0, 'items');
    }
}
