<?php

namespace Tests\Feature;

use App\Models\FieldClaim;
use App\Models\FieldClientKey;
use App\Models\FieldLocation;
use App\Models\FieldOffer;
use App\Models\FieldOutbox;
use App\Models\FieldResult;
use App\Models\Instructor;
use App\Models\PracticalEnrollment;
use App\Services\Field\Claims;
use App\Services\Field\Lookup;
use App\Services\Field\PracticalRules;
use App\Services\Field\Upward;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\TestCase;

/**
 * The data flow review with Hal's agent (user, 2026-12-26): alternate dates
 * fill classes, NexusLMS is told when a student's part of a class is over
 * (class_done), expired claims are released on a schedule, and a dismissal
 * opens again only when NexusLMS sends that a retest is allowed.
 */
class InstructorDmzClassFlowTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmz.kind' => 'instructor']);
        FieldLocation::create(['name' => 'DFW Local']);
    }

    private function day(int $n): string
    {
        return now(config('dmz.local_timezone'))->addDays($n)->toDateString();
    }

    private function practical(int $id, string $last, ?string $preferred, ?string $alternate = null, array $lessonExtra = []): PracticalEnrollment
    {
        $e = PracticalRules::cleanEnrollment(['lms_enrollment_id' => $id, 'code' => sprintf('CCCC-CCCC-CC%02d', $id), 'status' => 'open',
            'student' => ['first_name' => 'Jo', 'last_name' => $last, 'email' => 'dropped@example.com'], 'course' => ['id' => 41, 'title' => 'Live Practicals'],
            'lessons' => [['lesson_id' => 9001, 'version' => 1, 'title' => 'Range', 'items' => []] + $lessonExtra, ['lesson_id' => 9002, 'version' => 1, 'title' => 'DT', 'items' => []]]]);

        return PracticalEnrollment::create($e + ['school_uid' => '01m9b3wwqg82chmfcjnc1b3eg9', 'school_name' => 'Harkins', 'bundle_hash' => 'x', 'seq' => $id,
            'preferences' => $preferred || $alternate ? ['preferred_date' => $preferred, 'alternate_date' => $alternate, 'locations' => ['DFW Local'], 'entered_by' => 'student', 'updated_at' => null] : null]);
    }

    private function as(string $email): array
    {
        $i = Instructor::firstOrCreate(['email' => $email], ['name' => 'Sam Instructor', 'type' => 'internal']);
        $i->forceFill(['password' => 'correct horse battery', 'totp_secret' => $this->secret, 'totp_confirmed_at' => now(), 'totp_last_step' => null])->save();
        $i->locations()->sync(FieldLocation::pluck('id'));
        $key = FieldClientKey::issue('aea_kiosk', 't')[1];
        $token = $this->withToken($key)->postJson('/v1/field/session', ['email' => $email, 'password' => 'correct horse battery', 'totp' => Totp::code($this->secret, Totp::step())])->json('session_token');

        return ['Authorization' => "Bearer {$key}", 'X-Field-Session' => $token];
    }

    /** A result for a claim, as the kiosk would have sent it. */
    private function fieldResult(FieldClaim $c, string $grade): FieldResult
    {
        $c->update(['status' => 'completed']); // as POST /results does

        return FieldResult::create(['uid' => (string) Str::uuid(), 'field_claim_id' => $c->id, 'practical_enrollment_id' => $c->practical_enrollment_id,
            'lesson_id' => $c->lesson_id, 'version' => 1, 'attempt' => 1, 'instructor_id' => $c->instructor_id, 'instructor_name' => 'Sam Instructor',
            'kind' => 'attempt', 'assessed_at' => now(), 'values' => [], 'grade' => $grade, 'items_missing' => [], 'mismatches' => [], 'body_hash' => 'x', 'status' => 'at_sun']);
    }

    public function test_the_alternate_date_fills_classes(): void
    {
        $this->practical(1, 'Able', $this->day(7), $this->day(8));   // alone on day 7: joins day 8
        $this->practical(2, 'Baker', $this->day(8));
        $this->practical(3, 'Clark', $this->day(8), $this->day(7));  // day 8 is bigger: stays
        $this->practical(4, 'Davis', $this->day(-1), $this->day(8)); // preferred passed: the alternate
        $this->practical(5, 'Evans', $this->day(10));                // no alternate: alone, still offered
        $this->artisan('dmz:dispatch:group')->expectsOutputToContain('2 proposed classes for 5 students');

        $big = FieldOffer::whereDate('session_date', $this->day(8))->sole();
        $fits = $big->students()->with('enrollment')->get()->mapWithKeys(fn ($s) => [$s->enrollment->student['last_name'] => $s->fit])->sortKeys()->all();
        $this->assertSame(['Able' => 'ALT_DATE_LOC1', 'Baker' => 'EXACT_DATE_LOC1', 'Clark' => 'EXACT_DATE_LOC1', 'Davis' => 'ALT_DATE_LOC1'], $fits);
        $this->assertSame(1, FieldOffer::whereDate('session_date', $this->day(10))->sole()->students()->count());
        $this->assertArrayNotHasKey('email', PracticalEnrollment::first()->student);
    }

    public function test_nexuslms_is_told_once_when_each_students_part_of_a_class_is_over(): void
    {
        $this->practical(1, 'Able', $this->day(7));
        $this->practical(2, 'Baker', $this->day(7));
        $this->artisan('dmz:dispatch:group');
        $sam = $this->as('sam@example.com');
        $this->withHeaders($sam)->postJson('/v1/field/offers/'.FieldOffer::sole()->uid.'/claim')->assertCreated();
        [$able, $baker] = [PracticalEnrollment::where('lms_enrollment_id', 1)->sole(), PracticalEnrollment::where('lms_enrollment_id', 2)->sole()];

        // Able passes lesson 1: lesson 2 still to come, so nothing yet (Hal: no reopening mid-session).
        $up = app(Upward::class);
        $r1 = $this->fieldResult(FieldClaim::where('practical_enrollment_id', $able->id)->where('lesson_id', 9001)->sole(), 'pass');
        $up->answers([['result_id' => $r1->uid, 'status' => 'recorded', 'outcome' => 'passed']]);
        $this->assertSame(0, FieldOutbox::where('kind', 'class_done')->count());
        $r2 = $this->fieldResult(FieldClaim::where('practical_enrollment_id', $able->id)->where('lesson_id', 9002)->sole(), 'retest_needed');
        $up->answers([['result_id' => $r2->uid, 'status' => 'recorded', 'outcome' => 'retest_needed']]);
        $done = FieldOutbox::where('kind', 'class_done')->sole();
        $this->assertEquals(['school_uid' => $able->school_uid, 'lms_enrollment_id' => 1, 'session_date' => $this->day(7), 'reason' => 'finished'], $done->payload);
        $up->answers([['result_id' => $r2->uid, 'status' => 'recorded', 'outcome' => 'retest_needed']]); // told again: still once
        $this->assertSame(1, FieldOutbox::where('kind', 'class_done')->count());

        // Baker didn't come: released one lesson at a time, with a neutral reason.
        [$b1, $b2] = FieldClaim::where('practical_enrollment_id', $baker->id)->orderBy('lesson_id')->get()->all();
        $this->withHeaders($sam)->deleteJson("/v1/field/claims/{$b1->uid}", ['reason' => 'no_show'])->assertNoContent();
        $this->assertSame(1, FieldOutbox::where('kind', 'class_done')->count());
        $this->withHeaders($sam)->deleteJson("/v1/field/claims/{$b2->uid}", ['reason' => 'no_show'])->assertNoContent();
        $this->assertSame('no_show', FieldOutbox::where('kind', 'class_done')->where('practical_enrollment_id', $baker->id)->sole()->payload['reason']);
        $this->withHeaders($sam)->deleteJson("/v1/field/claims/{$b2->uid}", ['reason' => 'sick'])->assertStatus(422);
    }

    public function test_expired_claims_are_released_on_a_schedule_and_told(): void
    {
        $this->practical(1, 'Able', $this->day(1));
        $this->artisan('dmz:dispatch:group');
        $sam = $this->as('sam@example.com');
        $this->withHeaders($sam)->postJson('/v1/field/offers/'.FieldOffer::sole()->uid.'/claim')->assertCreated();
        $this->assertSame(0, app(Claims::class)->expire());

        $this->travel(9)->days();
        $this->assertSame(2, app(Claims::class)->expire());
        $this->assertSame(0, FieldClaim::where('status', 'active')->count());
        $this->assertSame('expired', FieldOutbox::where('kind', 'class_done')->sole()->payload['reason']);
    }

    public function test_a_session_given_up_sends_class_cancelled_and_no_class_done(): void
    {
        $this->practical(1, 'Able', $this->day(7));
        $this->artisan('dmz:dispatch:group');
        $sam = $this->as('sam@example.com');
        $session = $this->withHeaders($sam)->postJson('/v1/field/offers/'.FieldOffer::sole()->uid.'/claim')->json('session_id');
        $this->withHeaders($sam)->deleteJson("/v1/field/sessions/{$session}")->assertNoContent();
        $this->assertSame(1, FieldOutbox::where('kind', 'class_cancelled')->count());
        $this->travel(9)->days();
        app(Claims::class)->expire();
        $this->assertSame(0, FieldOutbox::where('kind', 'class_done')->count());
    }

    public function test_a_dismissal_opens_again_only_when_nexuslms_allows_a_retest(): void
    {
        $p = $this->practical(1, 'Able', $this->day(7));
        $this->artisan('dmz:dispatch:group');
        $sam = $this->as('sam@example.com');
        $this->withHeaders($sam)->postJson('/v1/field/offers/'.FieldOffer::sole()->uid.'/claim')->assertCreated();
        $r = $this->fieldResult(FieldClaim::where('lesson_id', 9001)->sole(), 'dismissed');
        app(Upward::class)->answers([['result_id' => $r->uid, 'status' => 'recorded', 'outcome' => 'held']]);
        $lookup = app(Lookup::class);
        $this->assertSame('held', $lookup->lessonState($p->fresh(), 9001)['status']);

        // NexusLMS sends the enrollment again with the dismissal it allowed a retest for.
        $again = PracticalRules::cleanEnrollment(['lms_enrollment_id' => 1, 'code' => $p->code, 'status' => 'open', 'student' => ['first_name' => 'Jo', 'last_name' => 'Able'],
            'course' => ['id' => 41, 'title' => 'Live Practicals'],
            'lessons' => [['lesson_id' => 9001, 'version' => 1, 'title' => 'Range', 'items' => [], 'retests_allowed' => [strtoupper($r->uid)]]]]);
        $p->update(['lessons' => $again['lessons']]);
        $this->assertSame('retest_needed', $lookup->lessonState($p->fresh(), 9001)['status']);
        $this->assertTrue(Lookup::claimable('retest_needed'));
    }
}
