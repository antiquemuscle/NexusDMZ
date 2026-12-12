<?php

namespace Tests\Feature;

use App\Models\FieldClass;
use App\Models\FieldLocation;
use App\Models\FieldOffer;
use App\Models\FieldOutbox;
use App\Models\Instructor;
use App\Models\PracticalEnrollment;
use App\Services\Field\Dispatch;
use App\Services\Field\PracticalRules;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** Instructor DMZ stage 5: the instructor's own pages. */
class InstructorDmzDashboardTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmz.kind' => 'instructor']);
        FieldLocation::create(['name' => 'DFW Local']);
        foreach ([1 => 'Able', 2 => 'Baker'] as $id => $last) {
            $e = PracticalRules::cleanEnrollment(['lms_enrollment_id' => $id, 'code' => "AAAA-AAAA-AAA{$id}", 'status' => 'open', 'customer_id' => 'cust-41',
                'student' => ['first_name' => 'Jo', 'last_name' => $last, 'email' => 'jo@example.com'], 'course' => ['id' => 41, 'title' => 'Live Practicals'],
                'lessons' => [['lesson_id' => 9001, 'version' => 1, 'title' => 'Range day', 'items' => [['key' => 'score', 'label' => 'Score', 'kind' => 'score', 'max' => 250]]]]]);
            PracticalEnrollment::create($e + ['school_uid' => '01m9b3wwqg82chmfcjnc1b3eg9', 'school_name' => 'Harkins', 'bundle_hash' => 'x', 'seq' => $id,
                'preferences' => ['preferred_date' => now()->addDays(5)->toDateString(), 'alternate_date' => null, 'locations' => ['DFW Local'], 'entered_by' => 'student', 'updated_at' => null]]);
        }
    }

    private function instructor(string $email): Instructor
    {
        $i = Instructor::create(['name' => ucfirst(explode('@', $email)[0]).' Instructor', 'email' => $email, 'type' => 'internal']);
        $i->locations()->sync(FieldLocation::pluck('id'));

        return $i;
    }

    public function test_an_instructor_claims_a_class_sees_it_prints_it_and_gives_it_up(): void
    {
        $sam = $this->instructor('sam@example.com');
        $pat = $this->instructor('pat@example.com');
        app(Dispatch::class)->group('test');
        $offer = FieldOffer::sole();

        $this->actingAs($sam, 'instructor')->get('/instructor')->assertOk()->assertSee('Classes offered to you (1)')->assertSee('Jo A.')->assertDontSee('Baker');
        $res = $this->post("/instructor/offers/{$offer->uid}/claim");
        $class = FieldClass::sole();
        $res->assertRedirect("/instructor/classes/{$class->uid}");
        $this->get("/instructor/classes/{$class->uid}")->assertOk()->assertSee('Jo Baker')->assertSee('Range day')->assertSee('to assess');
        $this->get('/instructor')->assertSee('Lessons waiting for your results (2)')->assertSee('Classes offered to you (0)');
        $this->get("/instructor/classes/{$class->uid}/audit-pack")->assertOk()->assertSee('Practical class record')->assertDontSee('jo@example.com');

        // Someone else's class is not theirs to see; a taken class can't be claimed.
        $this->actingAs($pat, 'instructor')->get("/instructor/classes/{$class->uid}")->assertNotFound();
        $this->post("/instructor/offers/{$offer->uid}/claim")->assertSessionHasErrors('offer');

        // Giving it up needs the tick, then tells NexusLMS.
        $this->actingAs($sam, 'instructor')->post("/instructor/classes/{$class->uid}/release")->assertSessionHasErrors('confirm');
        $this->post("/instructor/classes/{$class->uid}/release", ['confirm' => '1'])->assertRedirect('/instructor');
        $this->assertSame(2, FieldOutbox::where('kind', 'class_cancelled')->count());
        $this->assertSame('cancelled', $offer->fresh()->status);
    }

    public function test_the_pages_need_a_signed_in_instructor(): void
    {
        $this->get('/instructor')->assertRedirect('/instructor/login');
    }
}
