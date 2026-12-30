<?php

namespace Tests\Feature;

use App\Models\FieldClaim;
use App\Models\FieldClientKey;
use App\Models\FieldLocation;
use App\Models\FieldOffer;
use App\Models\FieldOutbox;
use App\Models\Instructor;
use App\Models\PracticalEnrollment;
use App\Models\User;
use App\Services\Field\PracticalRules;
use App\Support\Totp;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** Instructor DMZ stage 4: dispatch (KIOSK-001 v1.1 section 6.2; intent/36 decision 28). */
class InstructorDmzDispatchTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    private string $date;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmz.kind' => 'instructor']);
        $this->date = now(config('dmz.local_timezone'))->addDays(7)->toDateString();
        foreach (['DFW Local', 'Waco / Central TX', 'Austin / Central TX'] as $n) {
            FieldLocation::create(['name' => $n]);
        }
        $this->practical(1, 'AAAA-AAAA-AAA1', 'Able', ['preferred_date' => $this->date, 'locations' => ['DFW Local', 'Waco / Central TX']]);
        $this->practical(2, 'AAAA-AAAA-AAA2', 'Baker', ['preferred_date' => $this->date, 'locations' => ['waco / central tx', 'DFW Local']]);
        $this->practical(3, 'AAAA-AAAA-AAA3', 'Clark', ['preferred_date' => $this->date, 'locations' => ['DFW Local']]);
        $this->practical(4, 'AAAA-AAAA-AAA4', 'Davis', ['preferred_date' => now(config('dmz.local_timezone'))->addDays(9)->toDateString(), 'locations' => ['Austin / Central TX']]);
        $this->practical(5, 'AAAA-AAAA-AAA5', 'Evans', null); // hasn't chosen
        $this->practical(6, 'AAAA-AAAA-AAA6', 'Fox', ['preferred_date' => now(config('dmz.local_timezone'))->subDay()->toDateString(), 'locations' => ['DFW Local']]); // date passed
        $this->practical(7, 'AAAA-AAAA-AAA7', 'Gray', ['preferred_date' => $this->date, 'locations' => ['Mars Base']]); // unknown place, same date: placed with the others
        $this->practical(8, 'AAAA-AAAA-AAA8', 'Hale', ['preferred_date' => now(config('dmz.local_timezone'))->addDays(12)->toDateString(), 'locations' => ['Mars Base']]); // nobody to group with: not placed
    }

    private function practical(int $id, string $code, string $last, ?array $prefs): void
    {
        $e = PracticalRules::cleanEnrollment(['lms_enrollment_id' => $id, 'code' => $code, 'status' => 'open',
            'student' => ['first_name' => 'Jo', 'last_name' => $last], 'course' => ['id' => 41, 'title' => 'Live Practicals: Level III'],
            'lessons' => [['lesson_id' => 9001, 'version' => 1, 'title' => 'Range', 'items' => []], ['lesson_id' => 9002, 'version' => 1, 'title' => 'DT', 'items' => []]]]);
        PracticalEnrollment::create($e + ['school_uid' => '01m9b3wwqg82chmfcjnc1b3eg9', 'school_name' => 'Harkins', 'bundle_hash' => 'x', 'seq' => $id,
            'preferences' => $prefs ? $prefs + ['alternate_date' => null, 'entered_by' => 'student', 'updated_at' => null] : null]);
    }

    private function as(string $email, array $locations, string $type = 'internal'): array
    {
        $i = Instructor::firstOrCreate(['email' => $email], ['name' => ucfirst(explode('@', $email)[0]).' Instructor', 'type' => $type]);
        $i->forceFill(['password' => 'correct horse battery', 'totp_secret' => $this->secret, 'totp_confirmed_at' => now(), 'totp_last_step' => null])->save();
        $i->locations()->sync(FieldLocation::whereIn('name', $locations)->pluck('id'));
        $key = FieldClientKey::issue($type === 'external' ? 'web_portal' : 'aea_kiosk', 't')[1];
        $token = $this->withToken($key)->postJson('/v1/field/session', ['email' => $email, 'password' => 'correct horse battery', 'totp' => Totp::code($this->secret, Totp::step())])->json('session_token');

        return ['Authorization' => "Bearer {$key}", 'X-Field-Session' => $token];
    }

    public function test_students_are_grouped_by_date_then_best_fit_location_and_offered_where_instructors_work(): void
    {
        $this->artisan('dmz:dispatch:group')->expectsOutputToContain('2 proposed classes for 5 students')->expectsOutputToContain('AAAA-AAAA-AAA8');
        $dfw = FieldOffer::whereHas('location', fn ($q) => $q->where('name', 'DFW Local'))->sole();
        $fits = $dfw->students()->with('enrollment')->get()->mapWithKeys(fn ($s) => [$s->enrollment->student['last_name'] => $s->fit])->all();
        $this->assertSame(['Able' => 'EXACT_DATE_LOC1', 'Baker' => 'EXACT_DATE_BACKUP_LOC', 'Clark' => 'EXACT_DATE_LOC1', 'Gray' => 'BEST_FIT_DATE_CONSOLIDATED'], $fits);

        // Offered only to instructors at that location, names shortened until claimed.
        $sam = $this->as('sam@example.com', ['DFW Local']);
        $pat = $this->as('pat@example.com', ['Waco / Central TX'], 'external');
        $this->withHeaders($sam)->getJson('/v1/field/offers')->assertOk()->assertJsonCount(1, 'offers')
            ->assertJsonPath('offers.0.location', 'DFW Local')->assertJsonPath('offers.0.students.0.name', 'Jo A.');
        $this->withHeaders($pat)->getJson('/v1/field/offers')->assertJsonCount(0, 'offers');
        $this->withHeaders($pat)->postJson("/v1/field/offers/{$dfw->uid}/claim")->assertNotFound();

        // The first to claim gets the class; NexusLMS will be told the class is set.
        $res = $this->withHeaders($sam)->postJson("/v1/field/offers/{$dfw->uid}/claim")->assertCreated()
            ->assertJsonPath('location', 'DFW Local')->assertJsonPath('session_date', $this->date)->assertJsonCount(4, 'students');
        $this->assertSame('Able', $res->json('students.0.package.student.last_name'));
        $this->assertSame(8, FieldClaim::where('status', 'active')->count());
        $this->assertSame(4, FieldOutbox::where('kind', 'class_set')->count());
        $pat = $this->as('pat@example.com', ['DFW Local', 'Waco / Central TX'], 'external');
        $this->withHeaders($pat)->postJson("/v1/field/offers/{$dfw->uid}/claim")->assertStatus(409)->assertJsonPath('error', 'offer_taken');

        // Grouping again keeps the claimed class and re-proposes the rest.
        $this->artisan('dmz:dispatch:group')->expectsOutputToContain('1 proposed class for 1 student');
        $this->assertSame('claimed', $dfw->fresh()->status);

        // Giving the class up cancels it and tells NexusLMS, so the students choose again.
        $this->withHeaders($sam)->deleteJson('/v1/field/sessions/'.$res->json('session_id'))->assertNoContent();
        $this->assertSame('cancelled', $dfw->fresh()->status);
        $this->assertSame(4, FieldOutbox::where('kind', 'class_cancelled')->count());
        $this->assertSame(0, FieldClaim::where('status', 'active')->count());
    }

    public function test_readiness_reaches_the_kiosk_with_gear_counts_and_notes_only_after_a_claim(): void
    {
        $clean = PracticalRules::cleanPreferences(['preferred_date' => $this->date, 'locations' => ['DFW Local'], 'entered_by' => 'student',
            'availability' => 'Weekends Only (Sat-Sun)', 'notes' => '  Left-handed  ', 'gear' => ['firearm_provider' => 'SCHOOL_LOANER', 'firearm_caliber' => '9mm', 'ammo_provider' => 'SCHOOL_PROVIDED', 'eye_provider' => 'STUDENT', 'ear_provider' => 'SCHOOL', 'junk' => 'x'],
            'rsvp' => ['status' => 'confirmed', 'class_date' => $this->date, 'answered_at' => now()->toIso8601String()]]);
        $this->assertSame('Left-handed', $clean['notes']);
        $this->assertArrayNotHasKey('junk', $clean['gear']);
        PracticalEnrollment::where('lms_enrollment_id', 1)->update(['preferences' => json_encode($clean)]);
        PracticalEnrollment::where('lms_enrollment_id', 3)->update(['preferences' => json_encode(PracticalRules::cleanPreferences(['preferred_date' => $this->date, 'locations' => ['DFW Local'], 'entered_by' => 'student', 'gear' => ['firearm_provider' => 'SCHOOL_LOANER']]))]);
        // A choice from before readiness keeps its old shape (no new keys).
        $this->assertSame(['preferred_date', 'alternate_date', 'locations', 'hubs', 'entered_by', 'updated_at'], array_keys(PracticalRules::cleanPreferences(['entered_by' => 'student'])));

        $this->artisan('dmz:dispatch:group');
        $dfw = FieldOffer::whereHas('location', fn ($q) => $q->where('name', 'DFW Local'))->sole();
        $sam = $this->as('sam@example.com', ['DFW Local']);
        $offer = $this->withHeaders($sam)->getJson('/v1/field/offers')->assertOk()
            ->assertJsonPath('offers.0.school_supplies', ['loaner_firearms' => 2, 'ammo' => 1, 'eye_protection' => 0, 'ear_protection' => 1]);
        $able = collect($offer->json('offers.0.students'))->firstWhere('name', 'Jo A.');
        $this->assertSame(['Weekends Only (Sat-Sun)', 'SCHOOL_LOANER'], [$able['availability'], $able['gear']['firearm_provider']]);
        $this->assertArrayNotHasKey('notes', $able);

        $res = $this->withHeaders($sam)->postJson("/v1/field/offers/{$dfw->uid}/claim")->assertCreated();
        $pkg = collect($res->json('students'))->firstWhere('package.student.last_name', 'Able')['package'];
        $this->assertSame(['Left-handed', 'confirmed', '9mm'], [$pkg['readiness']['notes'], $pkg['readiness']['rsvp']['status'], $pkg['readiness']['gear']['firearm_caliber']]);
        $claims = $this->withHeaders($sam)->getJson('/v1/field/claims')->assertOk()->json('claims');
        $this->assertSame('confirmed', collect($claims)->firstWhere('code', 'AAAA-AAAA-AAA1')['readiness']['rsvp']['status']);
        $this->withHeaders($sam)->postJson('/v1/field/enrollments/lookup', ['code' => 'AAAA-AAAA-AAA1', 'last_name' => 'Able'])->assertOk()->assertJsonPath('readiness.availability', 'Weekends Only (Sat-Sun)');
    }

    public function test_today_is_the_local_day_not_utcs(): void
    {
        // 7 PM Central on 12 Dec is already 13 Dec in UTC: a class dated 12 Dec is still today's.
        $this->travelTo(Carbon::parse('2026-12-13 01:00:00', 'UTC'));
        PracticalEnrollment::query()->delete();
        $this->practical(21, 'BBBB-BBBB-BBB1', 'Ivy', ['preferred_date' => '2026-12-12', 'locations' => ['DFW Local']]);
        $this->practical(22, 'BBBB-BBBB-BBB2', 'Jay', ['preferred_date' => '2026-12-12', 'locations' => ['DFW Local']]);
        $this->artisan('dmz:dispatch:group')->expectsOutputToContain('1 proposed class for 2 students');
        $sam = $this->as('sam@example.com', ['DFW Local']);
        $this->withHeaders($sam)->getJson('/v1/field/offers')->assertOk()->assertJsonCount(1, 'offers')->assertJsonPath('offers.0.session_date', '2026-12-12');

        // At 6 AM UTC on 13 Dec it is midnight in Texas: 12 Dec has passed.
        $this->travelTo(Carbon::parse('2026-12-13 06:00:00', 'UTC'));
        $sam = $this->as('sam@example.com', ['DFW Local']);
        $this->withHeaders($sam)->getJson('/v1/field/offers')->assertOk()->assertJsonCount(0, 'offers');
    }

    public function test_ops_manage_locations_and_dispatch_on_the_admin_pages(): void
    {
        $ops = User::create(['name' => 'Ops', 'email' => 'ops@example.com', 'password' => Hash::make('x'), 'level' => 'OPS']);
        $i = Instructor::create(['name' => 'Sam Instructor', 'email' => 'sam@example.com', 'type' => 'internal']);
        // Round 10: hubs come from the Sun; a local location is no longer added on the page.
        $this->actingAs($ops)->post('/admin/locations', ['name' => 'San Antonio'])->assertStatus(409);
        FieldLocation::create(['name' => 'San Antonio']);
        $dfw = FieldLocation::byName('DFW Local');
        $this->post("/admin/instructors/{$i->id}/locations", ['locations' => [$dfw->id]])->assertSessionHas('status');
        $this->assertSame(['DFW Local'], $i->locations()->pluck('name')->all());
        $this->get('/admin/instructors')->assertOk()->assertSee('San Antonio');
        $this->get('/admin/dispatch')->assertOk()->assertSee('Mars Base')->assertSee('unknown');
        $this->post('/admin/dispatch/group')->assertSessionHas('status');
        $this->get('/admin/dispatch')->assertOk()->assertSee('1st choice')->assertSee('Sam Instructor')->assertSee('none assigned');
        $offer = FieldOffer::where('status', 'proposed')->first();
        $this->post("/admin/dispatch/offers/{$offer->id}/cancel")->assertSessionHas('status');
        $this->assertSame('cancelled', $offer->fresh()->status);
    }
}
