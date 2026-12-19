<?php

namespace Tests\Feature;

use App\Models\EnrollmentRequest;
use App\Models\Platform;
use App\Models\PlatformKey;
use App\Models\School;
use App\Services\Enroll\Catalogs;
use Illuminate\Testing\TestResponse;

/**
 * Enrollment routing (AEA-REF-ROUTE-001, user 2026-12-13): an onboarding
 * order names a course by its routing code and language; a code taught at
 * another school is refused with that school; the bundled and retail MMPI-3
 * follow their order rules.
 */
class EnrollRoutingTest extends IntakeTestCase
{
    private string $token;

    private School $ce;

    protected function setUp(): void
    {
        parent::setUp();
        $course = fn (int $id, string $code, string $lang, array $extra = []) => ['id' => $id, 'title' => "Course {$id}", 'state_course_id' => null, 'code' => $code, 'language' => $lang] + $extra;
        // The certified school (here the test school): Level III classroom EN/ES and the bundled MMPI-3.
        app(Catalogs::class)->store($this->school, [
            'school' => ['slug' => 'aea-f31084201'],
            'courses' => [
                $course(12, 'AEA-L3-CLASS-EN', 'en', ['pair_id' => 13]), $course(13, 'AEA-L3-CLASS-ES', 'es', ['pair_id' => 12]),
                $course(18, 'AEA-MMPI-EN', 'en', ['requires_any' => ['AEA-L3-CLASS-EN', 'AEA-L3-CLASS-ES', 'AEA-L3-REN-CLASS-EN']]),
                $course(8, 'AEA-OC', 'en'),
            ],
            'packages' => [], 'fields' => [], 'groups' => [], 'unpublished_course_ids' => [30], 'unpublished_course_codes' => ['AEA-BATON-CLASS'], 'unpublished_package_ids' => [],
        ]);
        // The CE school: the retail MMPI-3, never with Level III.
        [$this->ce] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'CE School');
        app(Catalogs::class)->store($this->ce, [
            'school' => ['slug' => 'aea-y24097801'],
            'courses' => [$course(23, 'AEA-MMPI-RETAIL-EN', 'en', ['excludes_any' => ['AEA-L3-CLASS-EN', 'AEA-L3-CLASS-ES']])],
            'packages' => [], 'fields' => [], 'groups' => [], 'unpublished_course_ids' => [], 'unpublished_package_ids' => [],
        ]);
        $platform = Platform::create(['name' => 'AeA onboarding', 'school_uids' => [$this->school->uid, $this->ce->uid]]);
        [, $this->token] = PlatformKey::issue($platform, 'test');
    }

    private function order(string $key, array $lines): TestResponse
    {
        return $this->withHeader('Authorization', 'Bearer '.$this->token)->json('POST', '/v1/enroll/orders',
            ['format_version' => '1', 'order_id' => "EAN{$key}", 'idempotency_key' => $key, 'source' => 'onboarding', 'line_items' => $lines]);
    }

    private function line(School $school, array $extra): array
    {
        return $extra + ['school_id' => $school->uid, 'type' => 'course', 'email' => 'routing.student@example.test', 'first_name' => 'Test', 'last_name' => 'Student'];
    }

    private function results(TestResponse $r): array
    {
        $req = EnrollmentRequest::where('receipt', $r->assertStatus(202)->json('receipt'))->first();

        return [$req->results, $req->lines];
    }

    public function test_the_catalog_carries_slug_code_language_and_rules(): void
    {
        $catalog = $this->withHeader('Authorization', 'Bearer '.$this->token)->getJson('/v1/enroll/catalog')->assertOk()->json('schools');
        $cert = collect($catalog)->firstWhere('slug', 'aea-f31084201');
        $this->assertSame($this->school->uid, $cert['school_id']);
        $this->assertSame('es', collect($cert['courses'])->firstWhere('code', 'AEA-L3-CLASS-ES')['language']);
        $this->assertSame(['AEA-L3-CLASS-EN', 'AEA-L3-CLASS-ES', 'AEA-L3-REN-CLASS-EN'], collect($cert['courses'])->firstWhere('id', 18)['requires_any']);
    }

    public function test_a_line_names_its_course_by_code_and_language(): void
    {
        [$results, $lines] = $this->results($this->order('r1', [
            $this->line($this->school, ['course_code' => 'AEA-L3-CLASS', 'language' => 'es']),   // base code + language
            $this->line($this->school, ['course_code' => 'aea-oc']),                                // case does not matter
            $this->line($this->school, ['course_code' => 'AEA-L3-CLASS-EN', 'course_id' => 13]),   // id and code disagree
            $this->line($this->school, ['course_code' => 'AEA-BATON-CLASS']),                       // pending
            $this->line($this->school, ['course_code' => 'AEA-NOPE']),
            $this->line($this->school, ['course_code' => 'AEA-OC', 'language' => 'es']),            // no Spanish OC here
        ]));
        // 2026-12-19: a line that can't go on waits for review (held), with its code.
        $this->assertSame(['accepted', 'accepted', 'held', 'held', 'held', 'held'], array_column($results, 'status'));
        $this->assertSame([13, 8], [$lines[0]['course_id'], $lines[1]['course_id']]);
        $this->assertSame(['code_mismatch', 'course_not_published', 'unknown_course', 'unknown_course'], array_column(array_slice($results, 2), 'code'));
    }

    public function test_a_code_at_another_school_is_refused_with_that_school(): void
    {
        [$results] = $this->results($this->order('r2', [$this->line($this->school, ['course_code' => 'AEA-MMPI-RETAIL-EN'])]));
        $this->assertSame('wrong_school', $results[0]['code']);
        $this->assertSame($this->ce->uid, $results[0]['school_id']);
        $this->assertSame(23, $results[0]['course_id']);
    }

    public function test_the_bundled_and_retail_mmpi_follow_their_order_rules(): void
    {
        // Bundled MMPI-3 alone: refused; with Level III: accepted.
        [$alone] = $this->results($this->order('r3', [$this->line($this->school, ['course_code' => 'AEA-MMPI-EN'])]));
        $this->assertSame('requires_course', $alone[0]['code']);
        [$bundled] = $this->results($this->order('r4', [
            $this->line($this->school, ['course_code' => 'AEA-L3-CLASS', 'language' => 'en']),
            $this->line($this->school, ['course_code' => 'AEA-MMPI-EN']),
        ]));
        $this->assertSame(['accepted', 'accepted'], array_column($bundled, 'status'));

        // Retail MMPI-3 with Level III in the same order: refused; alone: accepted.
        [$clash] = $this->results($this->order('r5', [
            $this->line($this->school, ['course_code' => 'AEA-L3-CLASS-EN']),
            $this->line($this->ce, ['course_code' => 'AEA-MMPI-RETAIL-EN']),
        ]));
        $this->assertSame(['accepted', 'held'], array_column($clash, 'status'));
        $this->assertSame('not_with', $clash[1]['code']);
        [$retail] = $this->results($this->order('r6', [$this->line($this->ce, ['course_code' => 'AEA-MMPI-RETAIL-EN'])]));
        $this->assertSame('accepted', $retail[0]['status']);
    }

    public function test_a_line_without_course_id_or_code_is_refused(): void
    {
        [$results] = $this->results($this->order('r7', [$this->line($this->school, []), $this->line($this->school, ['course_id' => 8])]));
        $this->assertSame(['held', 'accepted'], array_column($results, 'status'));
        $this->assertSame('invalid', $results[0]['code']);
    }
}
