<?php

namespace Tests\Feature;

use App\Models\Level;
use App\Models\PracticalEnrollment;
use App\Models\Satellite;
use App\Models\SunKey;
use App\Models\User;
use App\Services\Relay\SunPush;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/**
 * Instructor DMZ stage 2 (intent/36; intent/32 decision 125): NexusLMS sends
 * practical enrollments and preferences to the Sun; the Sun pushes them to
 * instructor DMZs only. As in SunRelayTest, both sides share one test
 * database: the push is captured, the database emptied, then delivered.
 */
class InstructorDmzEnrollmentsTest extends IntakeTestCase
{
    private array $batches = [];

    private function enrollment(int $id = 501, array $over = []): array
    {
        return array_replace_recursive([
            'lms_enrollment_id' => $id, 'code' => 'K7M4-9X2P-QR8D', 'status' => 'open', 'customer_id' => 'cust-41',
            'student' => ['first_name' => 'Jordan', 'last_name' => 'Example', 'email' => 'jordan@example.com', 'ssn' => '900-12-3456', 'dob' => '1990-01-01'],
            'course' => ['id' => 41, 'title' => 'Live Practicals: Level III'],
            'lessons' => [[
                'lesson_id' => 9001, 'version' => 3, 'title' => 'Live-fire range (B-27)', 'template' => 'range_b27', 'expected_hours' => 2,
                'required_documents' => ['release_rel_001', 'host_range_waiver'],
                'items' => [
                    ['key' => 'range_qualification.b27_score', 'label' => 'B-27 score', 'kind' => 'score', 'max' => 250, 'pass_mark' => 175, 'required_to_pass' => true, 'client_visible' => true],
                    ['key' => 'range_qualification.safety', 'label' => 'Range safety', 'kind' => 'pass_fail', 'required_to_pass' => true],
                    ['key' => 'media.b27_target', 'label' => 'B-27 target photo', 'kind' => 'attachment', 'document_type' => 'b27_target', 'required_to_pass' => true],
                ],
                'secret_note' => 'never kept',
            ]],
            'ada' => ['anything' => 'never kept'],
        ], $over);
    }

    private function putEnrollments(array ...$enrollments)
    {
        return $this->signed('PUT', '/v1/practical/enrollments', ['format_version' => '1', 'enrollments' => $enrollments]);
    }

    private function capture(): void
    {
        Http::fake(function (Request $request) {
            if (json_decode($request->body(), true)['items'] !== []) {
                $this->batches[] = $request->body();
            }

            return Http::response(['applied' => 1]);
        });
    }

    private function instructorDmz(): Satellite
    {
        return Satellite::create(['name' => 'instructordmz', 'kind' => 'instructor', 'url' => 'https://instructordmz.example', 'key_id' => 'sun_i', 'secret' => Crypt::encryptString(str_repeat('i', 48))]);
    }

    public function test_the_sun_keeps_only_known_fields_and_counts_changes(): void
    {
        $this->putEnrollments($this->enrollment())->assertOk()->assertJsonPath('results.0.result', 'created');
        $this->putEnrollments($this->enrollment())->assertJsonPath('results.0.result', 'unchanged');
        $this->putEnrollments($this->enrollment(501, ['status' => 'closed']))->assertJsonPath('results.0.result', 'updated');
        $this->putEnrollments($this->enrollment(502))->assertJsonPath('results.0.result', 'code_in_use');
        $this->putEnrollments($this->enrollment(503, ['code' => 'bad']))->assertUnprocessable();
        $this->putEnrollments($this->enrollment(504, ['lessons' => [['items' => [['kind' => 'essay']]]]]))->assertUnprocessable();

        $row = PracticalEnrollment::sole();
        $json = json_encode($row->toArray());
        $this->assertStringNotContainsString('900-12-3456', $json);
        $this->assertStringNotContainsString('1990-01-01', $json);
        $this->assertStringNotContainsString('never kept', $json);
        $this->assertEquals(['first_name' => 'Jordan', 'last_name' => 'Example'], $row->student); // no email kept (2026-12-26)
        $this->assertSame(175, $row->lessons[0]['items'][0]['pass_mark']);

        $prefs = ['lms_enrollment_id' => 501, 'preferred_date' => '2026-12-19', 'alternate_date' => '2026-12-20', 'locations' => ['DFW Local', 'Waco / Central TX'], 'entered_by' => 'student'];
        $seq = $row->seq;
        $this->signed('PUT', '/v1/practical/preferences', ['format_version' => '1', 'preferences' => [$prefs, ['lms_enrollment_id' => 999, 'entered_by' => 'staff']]])
            ->assertOk()->assertJsonPath('results.0.result', 'stored')->assertJsonPath('results.1.result', 'unknown_enrollment');
        $this->assertGreaterThan($seq, $row->fresh()->seq);
        $this->signed('PUT', '/v1/practical/preferences', ['format_version' => '1', 'preferences' => [$prefs]])->assertJsonPath('results.0.result', 'unchanged');
    }

    public function test_the_sun_pushes_practical_enrollments_to_instructor_dmzs_only(): void
    {
        $this->putEnrollments($this->enrollment())->assertOk();
        $this->signed('PUT', '/v1/practical/preferences', ['format_version' => '1', 'preferences' => [
            ['lms_enrollment_id' => 501, 'preferred_date' => '2026-12-19', 'locations' => ['DFW Local'], 'entered_by' => 'student'],
        ]])->assertOk();
        $satellite = Satellite::create(['name' => 'lonestar', 'url' => 'https://sat.example', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        $instructor = $this->instructorDmz();

        $this->capture();
        app(SunPush::class)->push($satellite);
        foreach ($this->batches as $b) {
            $this->assertStringNotContainsString('K7M4-9X2P-QR8D', $b, 'a satellite never gets practical enrollments');
        }
        $this->batches = [];

        $this->assertSame(1, app(SunPush::class)->backlog($instructor)['practical']);
        $this->assertNull(app(SunPush::class)->push($instructor)['error']);
        $this->assertSame(0, app(SunPush::class)->backlog($instructor->fresh())['practical']);
        Http::assertSent(fn (Request $r) => $r->url() === 'https://instructordmz.example/v1/sun/batch');
        $this->assertCount(1, $this->batches);
        $sent = json_decode($this->batches[0], true)['items'];
        $this->assertSame(['practical_enrollment'], array_unique(array_column($sent, 'kind')), 'only practical enrollments go to an instructor DMZ');

        // Nothing new: nothing more sent.
        app(SunPush::class)->push($instructor->fresh());
        $this->assertCount(1, $this->batches);

        // The instructor DMZ receives it.
        config(['dmz.kind' => 'instructor']);
        Artisan::call('migrate:fresh');
        SunKey::create(['key_id' => 'sun_i', 'secret' => Crypt::encryptString(str_repeat('i', 48))]);
        $this->signed('POST', '/v1/sun/batch', json_decode($this->batches[0], true), 'sun_i', str_repeat('i', 48))->assertOk()->assertJsonPath('applied', 1);
        $p = PracticalEnrollment::sole();
        $this->assertSame('K7M4-9X2P-QR8D', $p->code);
        $this->assertSame(['DFW Local'], $p->preferences['locations']);
        $this->assertSame('range_qualification.b27_score', $p->lessons[0]['items'][0]['key']);

        // Older positions never overwrite newer ones; anything but practical enrollments is refused here.
        $this->signed('POST', '/v1/sun/batch', json_decode($this->batches[0], true), 'sun_i', str_repeat('i', 48))->assertJsonPath('skipped', 1);
        $this->signed('POST', '/v1/sun/batch', ['format_version' => '1', 'items' => [['kind' => 'student', 'dmz_id' => 'dmz_x']]], 'sun_i', str_repeat('i', 48))->assertUnprocessable();

        // Ops sees it on the instructor DMZ's admin pages.
        $ops = User::create(['name' => 'Ops', 'email' => 'ops@example.com', 'password' => Hash::make('x'), 'level' => 'OPS']);
        $this->assertTrue(Level::byCode('OPS')->allows('field.enrollments'));
        $this->actingAs($ops)->get('/admin/practicals?q=example')->assertOk()->assertSee('K7M4-9X2P-QR8D')->assertSee('DFW Local');
        $this->get("/admin/practicals/{$p->id}")->assertOk()->assertSee('Live-fire range (B-27)')->assertSee('pass at 175');
    }

    public function test_the_practical_intake_is_not_on_the_instructor_dmz(): void
    {
        config(['dmz.kind' => 'instructor']);
        $this->putEnrollments($this->enrollment())->assertNotFound();
    }
}
