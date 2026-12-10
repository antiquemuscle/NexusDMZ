<?php

namespace Tests\Feature;

use App\Models\Answer;
use App\Models\Enrollment;
use App\Models\FeedItem;
use App\Models\Person;
use App\Models\Question;
use App\Models\Satellite;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Models\SunKey;
use App\Services\Purge;
use App\Services\Relay\SunPush;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Http;

/**
 * The planetary model, first slice: the Sun pushes to a satellite. Both
 * sides run in one test database here: the Sun's push is captured, the
 * database is emptied, then the captured batches are posted to the
 * satellite's endpoint as the Sun would.
 */
class SunRelayTest extends IntakeTestCase
{
    /** @var list<string> captured request bodies */
    private array $batches = [];

    private function sunWithData(): Satellite
    {
        $dmzId = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
        $e = fn ($id, $type, $payload, $at = '2026-12-08T10:00:00Z') => ['id' => $id, 'type' => $type, 'occurred_at' => $at, 'payload' => $payload + ['dmz_student_id' => $dmzId, 'lms_user_id' => 10]];
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            $e('e1', 'enrollment.created', ['lms_enrollment_id' => 77, 'lms_course_id' => 3, 'course_title' => 'Course', 'company_id' => 'HARBOR', 'status' => 'active']),
            $e('e2', 'question.answered', ['lms_enrollment_id' => 77, 'serial' => 'Q-1', 'version' => 1, 'correct' => true, 'kind' => 'exam'], '2026-12-08T10:05:00Z'),
        ]])->assertOk();
        $this->signed('PUT', '/v1/bank/questions', ['format_version' => '1', 'questions' => [
            ['serial' => 'Q-1', 'version' => 1, 'concentration_code' => 'C1', 'content' => ['type' => 'single', 'text' => 'What?']],
        ]])->assertOk();

        return Satellite::create(['name' => 'test', 'url' => 'https://sat.example', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
    }

    private function capture(): void
    {
        Http::fake(function (Request $request) {
            // The round 3 last batch of a run (nothing to send) isn't counted here.
            if (json_decode($request->body(), true)['items'] !== []) {
                $this->batches[] = $request->body();
            }

            return Http::response(['applied' => 1]);
        });
    }

    /** Empty the database, give the "satellite" its Sun key, and post the captured batches. */
    private function deliverToSatellite(): void
    {
        Artisan::call('migrate:fresh');
        SunKey::create(['key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48))]);
        foreach ($this->batches as $body) {
            $this->signed('POST', '/v1/sun/batch', json_decode($body, true), 'sun_k', str_repeat('s', 48))->assertOk();
        }
    }

    public function test_the_sun_pushes_students_events_and_questions_and_the_satellite_rebuilds_them(): void
    {
        $satellite = $this->sunWithData();
        $dmzId = Person::sole()->dmz_id;
        $this->capture();
        $result = app(SunPush::class)->push($satellite);

        $this->assertNull($result['error']);
        $this->assertSame(['feed' => 0, 'questions' => 0], app(SunPush::class)->backlog($satellite->fresh()));
        Http::assertSent(fn (Request $r) => $r->url() === 'https://sat.example/v1/sun/batch' && $r->hasHeader('X-NexusDMZ-Signature'));

        // Nothing new: nothing sent.
        $count = count($this->batches);
        app(SunPush::class)->push($satellite->fresh());
        $this->assertCount($count, $this->batches);

        $this->deliverToSatellite();
        $school = School::sole();
        $this->assertSame('01abcdefghjkmnpqrstvwxyz01', $school->uid);
        $this->assertTrue($school->via_sun);
        $this->assertSame($dmzId, Person::sole()->dmz_id, 'the Sun\'s DMZ ID is kept');
        $this->assertSame(10, (int) SchoolStudent::sole()->lms_user_id);
        $this->assertSame('HARBOR', Enrollment::sole()->company_id);
        $this->assertSame(1, Answer::count());
        $this->assertSame('C1', Question::sole()->concentration_code);
        // The satellite's own console feed is filled, like any DMZ's.
        $this->assertTrue(FeedItem::where('type', 'student.updated')->exists());
        $this->assertTrue(FeedItem::where('type', 'question.answered')->exists());

        // The same batches again change nothing.
        foreach ($this->batches as $body) {
            $this->signed('POST', '/v1/sun/batch', json_decode($body, true), 'sun_k', str_repeat('s', 48))->assertOk();
        }
        $this->assertSame(1, Answer::count());
        $this->assertSame(1, Person::count());
    }

    public function test_a_purge_on_the_sun_reaches_the_satellite(): void
    {
        $satellite = $this->sunWithData();
        $dmzId = Person::sole()->dmz_id;
        $this->capture();
        app(SunPush::class)->push($satellite);
        app(Purge::class)->person($dmzId, 'test');
        app(SunPush::class)->push($satellite->fresh());

        $this->deliverToSatellite();
        $this->assertSame(0, Person::count());
        $this->assertTrue(FeedItem::where('type', 'student.purged')->where('dmz_id', $dmzId)->exists());
    }

    public function test_a_satellite_limited_to_other_schools_gets_nothing_from_this_one(): void
    {
        $satellite = $this->sunWithData();
        $satellite->update(['school_uids' => ['01zzzzzzzzzzzzzzzzzzzzzzzz']]);
        $this->capture();
        app(SunPush::class)->push($satellite);

        // Only the Sun's levels (they go to every satellite, user 2026-12-10).
        $kinds = collect($this->batches)->flatMap(fn ($b) => array_column(json_decode($b, true)['items'], 'kind'))->unique()->values()->all();
        $this->assertSame(['level'], $kinds);
        $this->assertSame(['feed' => 0, 'questions' => 0], app(SunPush::class)->backlog($satellite->fresh()), 'positions still move on');
    }

    public function test_a_refused_batch_keeps_the_position_and_the_reason(): void
    {
        $satellite = $this->sunWithData();
        Http::fake(['*' => Http::response(['error' => 'bad_signature'], 401)]);
        $result = app(SunPush::class)->push($satellite);

        $this->assertStringContainsString('401', $result['error']);
        $satellite->refresh();
        $this->assertSame(0, (int) $satellite->feed_cursor);
        $this->assertStringContainsString('bad_signature', $satellite->last_error);
    }

    public function test_the_batch_endpoint_needs_a_live_sun_key(): void
    {
        $this->signed('POST', '/v1/sun/batch', ['format_version' => '1', 'items' => []])->assertStatus(401); // a school key is not a Sun key
        SunKey::create(['key_id' => 'sun_old', 'secret' => Crypt::encryptString(str_repeat('o', 48)), 'revoked_at' => now()]);
        $this->signed('POST', '/v1/sun/batch', ['format_version' => '1', 'items' => []], 'sun_old', str_repeat('o', 48))->assertStatus(401);
    }

    public function test_a_known_person_on_a_new_login_reaches_the_feed(): void
    {
        $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101']);
        [, $key, $secret] = $this->connectSchool('01bbbbbbbbbbbbbbbbbbbbbbbb', 'Second');
        $before = FeedItem::count();
        $this->register(44, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'], [$key, $secret])->assertJsonPath('match', 'known');
        $this->assertSame($before + 1, FeedItem::count());
    }
}
