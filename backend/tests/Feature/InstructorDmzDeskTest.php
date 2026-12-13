<?php

namespace Tests\Feature;

use App\Models\FieldClaim;
use App\Models\FieldClientKey;
use App\Models\FieldResult;
use App\Models\Instructor;
use App\Models\PracticalEnrollment;
use App\Services\Field\PracticalRules;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** Instructor DMZ stage 3 (instructor API 4.2-4.7): lookup, claims, classes, results, files. */
class InstructorDmzDeskTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private array $auth = [];

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmz.kind' => 'instructor']);
        Storage::fake('local');
        $this->practical(501, 'K7M4-9X2P-QR8D', 'Example');
        $this->practical(502, 'B2H8-6T4M-WQ3C', 'Sample');
    }

    private function practical(int $id, string $code, string $last): PracticalEnrollment
    {
        $e = PracticalRules::cleanEnrollment([
            'lms_enrollment_id' => $id, 'code' => $code, 'status' => 'open', 'customer_id' => 'cust-41',
            'student' => ['first_name' => 'Jordan', 'last_name' => $last, 'email' => 'j@example.com'],
            'course' => ['id' => 41, 'title' => 'Live Practicals: Level III'],
            'lessons' => [
                ['lesson_id' => 9001, 'version' => 3, 'title' => 'Live-fire range (B-27)', 'template' => 'range_b27', 'required_documents' => ['release_rel_001'], 'items' => [
                    ['key' => 'b27_score', 'label' => 'B-27 score', 'kind' => 'score', 'max' => 250, 'pass_mark' => 175, 'required_to_pass' => true],
                    ['key' => 'range_safety', 'label' => 'Range safety', 'kind' => 'pass_fail', 'required_to_pass' => true],
                    ['key' => 'grip', 'label' => 'Grip', 'kind' => 'rating', 'max' => 5],
                    ['key' => 'conduct_safety', 'label' => 'Safety conduct', 'kind' => 'rating', 'max' => 5, 'min' => 3, 'required_to_pass' => true],
                    ['key' => 'b27_target', 'label' => 'B-27 target', 'kind' => 'attachment', 'document_type' => 'b27_target', 'required_to_pass' => true],
                    ['key' => 'notes', 'label' => 'Notes', 'kind' => 'note'],
                ]],
                ['lesson_id' => 9002, 'version' => 1, 'title' => 'Defensive tactics', 'items' => [
                    ['key' => 'dt_hours', 'label' => 'DT hours', 'kind' => 'hours', 'min' => 10, 'required_to_pass' => true],
                ]],
            ],
        ]);

        return PracticalEnrollment::create($e + ['school_uid' => '01m9b3wwqg82chmfcjnc1b3eg9', 'school_name' => 'Harkins (DT/Range)', 'bundle_hash' => 'x', 'seq' => $id]);
    }

    /** Signs in an instructor and returns the headers for their calls. */
    private function as(string $email, string $type = 'internal', string $kind = 'aea_kiosk'): array
    {
        $i = Instructor::firstOrCreate(['email' => $email], ['name' => Str::title(explode('@', $email)[0]).' Instructor', 'licence_no' => 'F'.crc32($email), 'type' => $type]);
        $i->forceFill(['password' => 'correct horse battery', 'totp_secret' => $this->secret, 'totp_confirmed_at' => now(), 'totp_last_step' => null])->save();
        $key = FieldClientKey::issue($kind, 'test')[1];
        $token = $this->withToken($key)->postJson('/v1/field/session', ['email' => $email, 'password' => 'correct horse battery', 'totp' => Totp::code($this->secret, Totp::step())])->assertCreated()->json('session_token');

        return ['Authorization' => "Bearer {$key}", 'X-Field-Session' => $token];
    }

    private function api(array $h, string $method, string $uri, array $body = []): TestResponse
    {
        return $this->withHeaders($h)->json($method, $uri, $body);
    }

    private function resultBody(string $claimId, array $over = []): array
    {
        return array_replace(['result_id' => (string) Str::uuid(), 'claim_id' => $claimId, 'lesson_id' => 9001, 'version' => 3, 'kind' => 'attempt',
            'assessed_at' => now()->subHour()->toIso8601String(), 'values' => ['b27_score' => 212, 'range_safety' => 'pass', 'grip' => 4, 'conduct_safety' => 4, 'notes' => 'Strong.'],
            'grade' => 'pass', 'safety_dismissal' => false,
            'files' => [
                ['file_ref' => 'b27_target', 'document_type' => 'b27_target', 'filename' => 't.jpg', 'content_type' => 'image/jpeg', 'size' => 9, 'sha256' => hash('sha256', 'jpegbytes')],
                ['file_ref' => 'rel1', 'document_type' => 'release_rel_001', 'filename' => 'r.pdf', 'content_type' => 'application/pdf', 'size' => 8, 'sha256' => hash('sha256', 'pdfbytes')],
            ]], $over);
    }

    public function test_lookup_needs_the_last_name_unless_scanned_and_misses_lock(): void
    {
        $sam = $this->as('sam@example.com');
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'k7m4 9x2p qr8d', 'last_name' => 'EXAMPLE'])->assertOk()
            ->assertJsonPath('student.last_name', 'Example')->assertJsonPath('customer_id', 'cust-41')
            ->assertJsonPath('lessons.0.status', 'available')->assertJsonMissingPath('student.email');
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D'])->assertUnprocessable();
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true])->assertOk();
        // A wrong name and a wrong code look the same.
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D', 'last_name' => 'Other'])->assertNotFound()->assertJsonPath('error', 'not_found');
        for ($n = 2; $n <= 9; $n++) {
            $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'AAAA-BBBB-CCC'.$n, 'last_name' => 'X'])->assertNotFound();
        }
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'AAAA-BBBB-CCCC', 'last_name' => 'X'])->assertStatus(423);
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true])->assertStatus(423);
        $this->artisan('dmz:instructor:unlock', ['email' => 'sam@example.com'])->assertSuccessful();
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true])->assertOk();
    }

    public function test_one_claim_per_lesson_and_the_package(): void
    {
        $sam = $this->as('sam@example.com');
        $pat = $this->as('pat@example.com', 'external', 'web_portal');
        $res = $this->api($sam, 'POST', '/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->assertCreated();
        $pkg = $res->json('package');
        $this->assertTrue($pkg['store_offline']);
        $this->assertSame('cust-41', $pkg['customer_id']);
        $this->assertSame('b27_score', $pkg['claims'][0]['items'][0]['key']);
        $this->assertSame(1, $pkg['claims'][0]['attempt']);
        $this->assertArrayNotHasKey('email', $pkg['student']);

        // Pat can't take the range lesson, but can claim the rest; never stores offline.
        $res = $this->api($pat, 'POST', '/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'last_name' => 'Example', 'lesson_ids' => 'all_available'])->assertCreated()
            ->assertJsonPath('refused.0.code', 'already_claimed')->assertJsonPath('refused.0.claimed_by', 'Sam Instructor');
        $this->assertFalse($res->json('package.store_offline'));
        $this->assertSame([9002], array_column($res->json('package.claims'), 'lesson_id'));
        $this->api($pat, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true])
            ->assertJsonPath('lessons.0.status', 'claimed')->assertJsonPath('lessons.1.status', 'mine');

        $this->api($sam, 'GET', '/v1/field/claims')->assertOk()->assertJsonCount(1, 'claims');
        $claim = FieldClaim::where('lesson_id', 9001)->sole();
        $this->api($pat, 'GET', "/v1/field/claims/{$claim->uid}/package")->assertNotFound();
        $this->api($sam, 'GET', "/v1/field/claims/{$claim->uid}/package")->assertOk()->assertJsonPath('package.claims.0.claim_id', $claim->uid);

        // Released, it can be claimed by someone else; an expired claim is given back too.
        $this->api($sam, 'DELETE', "/v1/field/claims/{$claim->uid}")->assertNoContent();
        $this->api($pat, 'POST', '/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->assertCreated();
        $this->travel(8)->days();
        $sam = $this->as('sam@example.com');
        $this->api($sam, 'POST', '/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->assertCreated();
    }

    public function test_results_files_mismatches_and_status(): void
    {
        $sam = $this->as('sam@example.com');
        $claimId = $this->api($sam, 'POST', '/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->json('package.claims.0.claim_id');

        // Bad values are refused with their keys.
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [$this->resultBody($claimId, ['values' => ['b27_score' => 300, 'nope' => 1, 'grip' => 9]])]])
            ->assertUnprocessable()->assertJsonPath('results.0.error', 'invalid')
            ->assertJsonStructure(['results' => [['errors' => ['values.b27_score', 'values.nope', 'values.grip']]]]);

        // A rating outside 1..max is refused; one under its pass minimum (`min`) is a valid value, not an error.
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [$this->resultBody($claimId, ['values' => ['b27_score' => 212, 'range_safety' => 'pass', 'conduct_safety' => 0]])]])
            ->assertUnprocessable()->assertJsonStructure(['results' => [['errors' => ['values.conduct_safety']]]]);

        // A pass with a B-27 under the pass mark and a rating under its minimum is accepted and both mismatches reported.
        $body = $this->resultBody($claimId, ['values' => ['b27_score' => 150, 'range_safety' => 'pass', 'conduct_safety' => 2]]);
        $res = $this->api($sam, 'POST', '/v1/field/results', ['results' => [$body]])->assertCreated()
            ->assertJsonPath('results.0.status', 'received')->assertJsonPath('results.0.mismatches.0.key', 'b27_score')
            ->assertJsonPath('results.0.mismatches.1.key', 'conduct_safety')->assertJsonCount(2, 'results.0.files_wanted');
        $wanted = collect($res->json('results.0.files_wanted'))->keyBy('file_ref');

        // The same result again is harmless; a different body under the same id is refused; a second attempt is refused.
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [$body]])->assertCreated();
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [array_replace($body, ['grade' => 'retest_needed'])]])->assertStatus(409)->assertJsonPath('results.0.error', 'result_conflict');
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [$this->resultBody($claimId)]])->assertStatus(409)->assertJsonPath('results.0.error', 'attempt_already_sent');

        // Files: checked against the notice, then the result is filed.
        $up = fn ($id, $bytes, $type) => $this->call('PUT', "/v1/field/files/{$id}", [], [], [], $this->transformHeadersToServerVars($sam + ['Content-Type' => $type, 'Accept' => 'application/json']), $bytes);
        $up($wanted['b27_target']['file_id'], 'wrongbyte', 'image/jpeg')->assertStatus(422);
        $up($wanted['b27_target']['file_id'], 'jpegbytes', 'image/jpeg')->assertOk()->assertJsonPath('result_status', 'received');
        $up($wanted['rel1']['file_id'], 'pdfbytes', 'application/pdf')->assertOk()->assertJsonPath('result_status', 'filed');
        Storage::disk('local')->assertExists('field-files/'.$wanted['rel1']['file_id']);
        $this->api($sam, 'GET', "/v1/field/results/{$body['result_id']}")->assertOk()->assertJsonPath('status', 'filed')->assertJsonPath('files_missing', []);
        $this->api($this->as('pat@example.com', 'external', 'web_portal'), 'GET', "/v1/field/results/{$body['result_id']}")->assertNotFound();

        // A correction needs a reason; the release already here isn't asked for again.
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [$this->resultBody($claimId, ['kind' => 'correction', 'corrects' => $body['result_id']])]])
            ->assertUnprocessable();
        $fix = $this->resultBody($claimId, ['kind' => 'correction', 'corrects' => $body['result_id'], 'reason' => 'Score keyed wrong; target shows 212.']);
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [$fix]])->assertCreated()->assertJsonPath('results.0.status', 'filed')
            ->assertJsonPath('results.0.files_wanted', [])->assertJsonPath('results.0.mismatches', []);

        // The lesson now waits for NexusLMS; the claim no longer expires.
        $this->assertSame('completed', FieldClaim::where('uid', $claimId)->value('status'));
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true])->assertJsonPath('lessons.0.status', 'awaiting_record');
        $this->api($sam, 'DELETE', "/v1/field/claims/{$claimId}")->assertStatus(409);
    }

    public function test_a_retest_starts_the_next_attempt(): void
    {
        $sam = $this->as('sam@example.com');
        $claimId = $this->api($sam, 'POST', '/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->json('package.claims.0.claim_id');
        $this->api($sam, 'POST', '/v1/field/results', ['results' => [$this->resultBody($claimId, ['values' => ['b27_score' => 150, 'range_safety' => 'pass'], 'grade' => 'retest_needed', 'files' => []])]])->assertCreated();
        // NexusLMS's answer comes in stage 6; here it is set by hand.
        FieldResult::query()->update(['status' => 'recorded', 'outcome' => 'retest_needed']);
        $this->api($sam, 'POST', '/v1/field/enrollments/lookup', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true])->assertJsonPath('lessons.0.status', 'retest_needed');
        $this->api($sam, 'POST', '/v1/field/claims', ['code' => 'K7M4-9X2P-QR8D', 'scanned' => true, 'lesson_ids' => [9001]])->assertCreated()->assertJsonPath('package.claims.0.attempt', 2);
    }

    public function test_a_whole_class_is_claimed_at_once(): void
    {
        $sam = $this->as('sam@example.com');
        $res = $this->api($sam, 'POST', '/v1/field/sessions', ['label' => 'DFW range day', 'session_date' => now()->addDays(2)->toDateString(), 'students' => [
            ['code' => 'K7M4-9X2P-QR8D', 'last_name' => 'Example', 'lessons' => 'all_available'],
            ['code' => 'B2H8-6T4M-WQ3C', 'scanned' => true, 'lessons' => [9001, 9999]],
            ['code' => 'ZZZZ-ZZZZ-ZZZZ', 'last_name' => 'Nobody', 'lessons' => 'all_available'],
        ]])->assertCreated()
            ->assertJsonPath('students.0.status', 'claimed')->assertJsonPath('students.1.status', 'partly_claimed')
            ->assertJsonPath('students.1.refused.0.code', 'no_such_lesson')->assertJsonPath('students.2.status', 'not_found');
        $sessionId = $res->json('session_id');
        $this->assertStringStartsWith('ses_', $sessionId);
        $this->assertCount(2, $res->json('students.0.package.claims'));
        $this->assertSame(now()->addDays(9)->endOfDay()->toIso8601ZuluString(), $res->json('expires_at'));

        $this->api($sam, 'GET', "/v1/field/sessions/{$sessionId}/package")->assertOk()->assertJsonCount(2, 'students');
        $this->api($sam, 'DELETE', "/v1/field/sessions/{$sessionId}")->assertNoContent();
        $this->assertSame(0, FieldClaim::where('status', 'active')->count());
    }
}
