<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\Person;
use App\Models\SchoolStudent;
use App\Services\Keys;
use App\Support\Signature;
use Illuminate\Testing\TestResponse;

/**
 * Duplicate resolution (user, 2026-12-22): a console previews retiring one
 * record of a student in favour of another, resolves it as one request,
 * NexusLMS's answers come back, the merge shows on the person, and a
 * rollback in mode "reverse" undoes every step that took effect.
 */
class DuplicateResolutionTest extends IntakeTestCase
{
    private array $key;

    private string $keep;

    private string $retire;

    protected function setUp(): void
    {
        parent::setUp();
        $console = Console::create(['name' => 'LEXaiNOVA', 'students' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'ops@example.test', 'companies' => null, 'see_questions' => false, 'students' => true]);

        // One person registered twice: the kept record has the full order, the retired one an early order.
        $this->retire = $this->register(52, 'Dup', 'Student', 'dup.student@example.test')->assertOk()->json('dmz_student_id');
        $this->keep = $this->register(51, 'Dup', 'Student', 'dupstudent@example.test')->assertOk()->json('dmz_student_id');
        $at = now()->subDay()->toIso8601String();
        $e = fn (string $id, string $who, int $user, int $enr, int $course, string $code, string $ean, string $status = 'active') => ['id' => $id, 'type' => 'enrollment.created', 'occurred_at' => $at, 'payload' => [
            'dmz_student_id' => $who, 'lms_user_id' => $user, 'lms_enrollment_id' => $enr, 'lms_course_id' => $course, 'course_code' => $code, 'company_id' => 'LNS', 'ean' => $ean, 'status' => $status]];
        $this->events([
            $e('r1', $this->retire, 52, 1001, 2, 'AEA-L2-EN', 'LNS-A'),      // also on the kept record: removed
            $e('r2', $this->retire, 52, 1004, 7, 'AEA-ROUTE', 'LNS-A'),      // only here: moved under its EAN
            $e('r3', $this->retire, 52, 1005, 8, 'AEA-OLD', 'LNS-A', 'cancelled'), // already removed: left alone
            $e('k1', $this->keep, 51, 1002, 2, 'AEA-L2-EN', 'LNS-B'),
            $e('k2', $this->keep, 51, 1003, 3, 'AEA-L3-CLASS-EN', 'LNS-B'),
        ]);
    }

    private function asConsole(string $method, string $uri, array $body = []): TestResponse
    {
        $json = $method === 'GET' ? '' : json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($this->key[0], $this->key[1], $method, $uri, $json) as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call($method, $uri, [], [], [], $server, $json);
    }

    private function events(array $list): void
    {
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => $list])->assertOk();
    }

    private function preview(): TestResponse
    {
        return $this->asConsole('GET', "/v1/console/students/{$this->keep}/duplicates/{$this->retire}?as=ops@example.test");
    }

    private function resolve(array $body = []): TestResponse
    {
        return $this->asConsole('POST', "/v1/console/students/{$this->keep}/duplicates/{$this->retire}/resolve?as=ops@example.test", $body + [
            'format_version' => '1', 'request_id' => 'DUP-20261222-0001', 'reason' => 'Duplicate account: same person, two onboarding orders',
            'reason_category' => 'other', 'investigation' => 'INV-TEST-0001',
        ]);
    }

    private function rollback(string $receipt, array $body = []): TestResponse
    {
        return $this->asConsole('POST', "/v1/console/duplicate-resolutions/{$receipt}/rollback?as=ops@example.test", $body + [
            'format_version' => '1', 'request_id' => 'DUP-20261222-0001-RB', 'reason' => 'Rolled back: wrong record kept', 'reason_category' => 'other', 'mode' => 'reverse',
        ]);
    }

    /** NexusLMS answers every line of the one inbox item. */
    private function answer(array $item, callable $result): void
    {
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'],
            'lines' => array_map($result, $item['lines'])]]])->assertOk();
    }

    public function test_the_preview_shows_the_plan_and_changes_nothing(): void
    {
        $this->asConsole('GET', "/v1/console/students/{$this->keep}/duplicates/{$this->retire}")->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->asConsole('GET', "/v1/console/students/{$this->keep}/duplicates/{$this->keep}?as=ops@example.test")->assertStatus(422)->assertJsonPath('error', 'same_person');

        $plan = $this->preview()->assertOk()->json('data');
        $this->assertSame([[1001, 'remove_duplicate'], [1004, 'move']], array_map(fn ($e) => [$e['lms_enrollment_id'], $e['action']], $plan['enrollments']));
        $this->assertSame([[52, 'switch_off']], array_map(fn ($l) => [$l['lms_user_id'], $l['action']], $plan['logins']));
        $this->assertSame([[], 64], [$plan['blockers'], strlen($plan['plan_hash'])]);
        $this->assertSame([$this->keep, 2], [$plan['keep']['dmz_student_id'], $plan['keep']['open_courses']]);
        $this->assertSame($plan['plan_hash'], $this->preview()->json('data.plan_hash'), 'the same records give the same plan');
        $this->assertSame(0, EnrollmentRequest::count());
    }

    public function test_progress_on_the_record_being_retired_blocks_it(): void
    {
        $this->events([['id' => 'p1', 'type' => 'enrollment.progress', 'occurred_at' => now()->toIso8601String(), 'payload' => [
            'dmz_student_id' => $this->retire, 'lms_user_id' => 52, 'lms_enrollment_id' => 1004, 'steps_completed' => 2, 'steps_total' => 8]]]);
        $plan = $this->preview()->json('data');
        $this->assertSame(['progress'], array_column($plan['blockers'], 'code'));
        $this->resolve(['plan_hash' => $plan['plan_hash']])->assertStatus(422)->assertJsonPath('error', 'blocked');
        $this->assertSame(0, EnrollmentRequest::count());
    }

    public function test_a_stale_plan_is_refused_with_the_new_one(): void
    {
        $old = $this->preview()->json('data.plan_hash');
        $this->events([['id' => 'k3', 'type' => 'enrollment.created', 'occurred_at' => now()->toIso8601String(), 'payload' => [
            'dmz_student_id' => $this->keep, 'lms_user_id' => 51, 'lms_enrollment_id' => 1006, 'lms_course_id' => 7, 'course_code' => 'AEA-ROUTE', 'company_id' => 'LNS', 'ean' => 'LNS-B', 'status' => 'active']]]);
        $res = $this->resolve(['plan_hash' => $old])->assertStatus(409)->assertJsonPath('error', 'plan_changed');
        $this->assertSame('remove_duplicate', collect($res->json('plan.enrollments'))->firstWhere('lms_enrollment_id', 1004)['action'], 'the kept record has that course now');
        $this->resolve(['plan_hash' => 'x'])->assertStatus(422)->assertJsonPath('error', 'invalid');
    }

    public function test_a_resolution_travels_to_nexuslms_merges_and_rolls_back(): void
    {
        $hash = $this->preview()->json('data.plan_hash');
        $data = $this->resolve(['plan_hash' => $hash])->assertStatus(202)->json('data');
        $this->assertSame($data['receipt'], $this->resolve(['plan_hash' => $hash])->assertStatus(202)->json('data.receipt'), 'the same request again');
        $this->assertSame([$this->keep, $this->retire, 'INV-TEST-0001'], [$data['resolution']['keep'], $data['resolution']['retire'], $data['resolution']['investigation']]);

        // The rollback waits for NexusLMS to finish.
        $this->rollback($data['receipt'])->assertStatus(409)->assertJsonPath('error', 'not_finished');

        $item = $this->signed('GET', '/v1/inbox')->assertOk()->json('items.0');
        $this->assertSame([
            ['enrollment_add', null, 51, 'LNS-A', 1004],
            ['enrollment_revoke', 1001, 52, null, null],
            ['enrollment_revoke', 1004, 52, null, null],
            ['student_status', null, 52, null, null],
            ['duplicate_link', null, 52, null, null],
        ], array_map(fn ($l) => [$l['type'], $l['lms_enrollment_id'] ?? null, $l['lms_user_id'], $l['ean'] ?? null, $l['ean_from_lms_enrollment_id'] ?? null], $item['lines']));
        $this->assertSame([false, $this->keep, $this->retire], [$item['lines'][3]['active'], $item['lines'][4]['merged_into'], $item['lines'][4]['from_dmz_student_id'] ?? $item['lines'][0]['from_dmz_student_id']]);

        $this->answer($item, fn ($l) => ['index' => $l['index']] + match ($l['type']) {
            'enrollment_add' => ['status' => 'enrolled', 'lms_enrollment_id' => 1100, 'lms_user_id' => 51],
            'enrollment_revoke' => ['status' => 'removed', 'lms_enrollment_id' => $l['lms_enrollment_id']],
            'student_status' => ['status' => 'deactivated', 'lms_user_id' => 52, 'schools' => 1, 'changed' => 1],
            'duplicate_link' => ['status' => 'linked', 'logins' => 1],
        });
        $read = $this->asConsole('GET', "/v1/console/student-requests/{$data['receipt']}")->assertOk()->json('data');
        $this->assertSame(['completed', ['enrolled', 'removed', 'removed', 'deactivated', 'linked']], [$read['status'], array_column(array_column($read['lines'], 'result'), 'status')]);

        // NexusLMS reports the merge: the person shows it, at the Sun and to the console.
        $this->events([['id' => 'm1', 'type' => 'student.merged', 'occurred_at' => now()->toIso8601String(), 'payload' => [
            'dmz_student_id' => $this->retire, 'lms_user_id' => 52, 'merged_into' => $this->keep, 'request' => 'DUP-20261222-0001', 'investigation' => 'INV-TEST-0001']]]);
        $this->assertSame($this->keep, Person::where('dmz_id', $this->retire)->value('merged_into'));
        $this->assertSame('same_person', SchoolStudent::where('lms_user_id', 52)->value('duplicate_resolution'));
        $this->assertSame($this->keep, $this->asConsole('GET', "/v1/console/students/{$this->retire}")->json('data.merged_into'));
        $this->assertSame(1, AuditEntry::where('action', 'student_merged')->count());
        $this->resolve(['request_id' => 'DUP-20261222-0002', 'plan_hash' => $hash])->assertStatus(422)->assertJsonPath('error', 'already_merged');

        // Roll back: every step that took effect, undone in reverse.
        $rb = $this->rollback($data['receipt'])->assertStatus(202)->json('data');
        $this->assertSame([$data['receipt'], 'reverse'], [$rb['rollback_of'], $rb['rollback_mode']]);
        $this->rollback($data['receipt'], ['request_id' => 'DUP-20261222-0001-RB2'])->assertStatus(409)->assertJsonPath('error', 'already_rolled_back');
        $this->rollback($rb['receipt'], ['request_id' => 'DUP-20261222-0001-RB3'])->assertNotFound(); // a rollback is not a resolution
        $back = collect($this->signed('GET', '/v1/inbox')->json('items'))->last();
        $this->assertSame([
            ['duplicate_link', null, 52, true],
            ['student_status', null, 52, null],
            ['enrollment_restore', 1004, 52, null],
            ['enrollment_restore', 1001, 52, null],
            ['enrollment_revoke', 1100, 51, null],
        ], array_map(fn ($l) => [$l['type'], $l['lms_enrollment_id'] ?? null, $l['lms_user_id'], $l['unlink'] ?? null], $back['lines']));
        $this->assertTrue($back['lines'][1]['active']);

        $this->events([['id' => 'm2', 'type' => 'student.unmerged', 'occurred_at' => now()->addMinute()->toIso8601String(), 'payload' => [
            'dmz_student_id' => $this->retire, 'lms_user_id' => 52, 'merged_into' => $this->keep, 'request' => 'DUP-20261222-0001-RB']]]);
        $this->assertNull(Person::where('dmz_id', $this->retire)->value('merged_into'));
        $this->assertNull(SchoolStudent::where('lms_user_id', 52)->value('duplicate_resolution'));
    }

    public function test_a_rollback_needs_a_known_mode(): void
    {
        $this->asConsole('POST', '/v1/console/duplicate-resolutions/enr_01aaaaaaaaaaaaaaaaaaaaaaaa/rollback?as=ops@example.test', [
            'format_version' => '1', 'request_id' => 'DUP-RB-0001', 'reason' => 'x', 'reason_category' => 'other', 'mode' => 'partial',
        ])->assertStatus(422)->assertJsonPath('error', 'invalid');
        $this->rollback('enr_01aaaaaaaaaaaaaaaaaaaaaaaa')->assertNotFound();
    }
}
