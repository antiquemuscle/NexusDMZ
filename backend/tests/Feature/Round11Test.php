<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\EnrollmentRequest;
use App\Models\FeedItem;
use App\Models\Report;
use App\Models\School;
use App\Models\SchoolStudent;
use App\Services\Keys;
use App\Support\Signature;
use Illuminate\Testing\TestResponse;

/**
 * Round 11 (NexusLMS intent/32 decisions 141-150, user 2026-12-17): an
 * allowed console revokes a student's enrollments and switches the
 * student off or on, with a reason, travelling to NexusLMS like a seat
 * revoke; NexusLMS's student.status shows on the student and in the feed.
 */
class Round11Test extends IntakeTestCase
{
    private array $key;

    private string $dmzId;

    protected function setUp(): void
    {
        parent::setUp();
        $console = Console::create(['name' => 'LEXaiNOVA', 'students' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->key = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'viewer@example.test', 'companies' => null, 'see_questions' => false]);
        AccessRule::create(['user' => 'manager@example.test', 'companies' => null, 'see_questions' => false, 'students' => true]);

        $this->dmzId = $this->register(41, 'Rev', 'Student', 'rev.student@example.test')->assertOk()->json('dmz_student_id');
        // The same student at a school outside this console's scope.
        [, $otherKey, $otherSecret] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz02', 'Other School');
        $this->register(77, 'Rev', 'Student', 'rev.student@example.test', [], [$otherKey, $otherSecret])->assertOk();
        $this->events([
            ['id' => 'e1', 'type' => 'enrollment.created', 'occurred_at' => now()->subDay()->toIso8601String(), 'payload' => [
                'dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'lms_course_id' => 2, 'course_code' => 'FED-CORE', 'company_id' => 'LNS', 'ean' => 'LNS000900', 'status' => 'active']],
            ['id' => 'e2', 'type' => 'enrollment.created', 'occurred_at' => now()->subDay()->toIso8601String(), 'payload' => [
                'dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 901, 'lms_course_id' => 3, 'course_code' => 'LTC-EN', 'company_id' => null, 'status' => 'active']],
            ['id' => 'e3', 'type' => 'enrollment.created', 'occurred_at' => now()->subDay()->toIso8601String(), 'payload' => [
                'dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 902, 'lms_course_id' => 4, 'company_id' => 'LNS', 'ean' => 'LNS000902', 'status' => 'cancelled']],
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

    private function revoke(array $body): TestResponse
    {
        return $this->asConsole('POST', "/v1/console/students/{$this->dmzId}/revoke?as=manager@example.test", $body + ['format_version' => '1', 'request_id' => 'REV-0001', 'reason' => 'Left the company', 'reason_category' => 'group_leader_request']);
    }

    public function test_only_an_allowed_console_user_revokes_and_a_reason_is_needed(): void
    {
        $body = ['format_version' => '1', 'request_id' => 'REV-0001', 'reason' => 'Left', 'reason_category' => 'other', 'all' => true];
        $this->asConsole('POST', "/v1/console/students/{$this->dmzId}/revoke", $body)->assertForbidden()->assertJsonPath('error', 'as_required');
        $this->asConsole('POST', "/v1/console/students/{$this->dmzId}/revoke?as=viewer@example.test", $body)->assertForbidden()->assertJsonPath('error', 'students_not_allowed');
        Console::query()->update(['students' => false]);
        $this->revoke(['all' => true])->assertForbidden()->assertJsonPath('error', 'students_not_allowed');
        Console::query()->update(['students' => true]);
        $this->revoke(['all' => true, 'reason' => ''])->assertStatus(422);
        $this->revoke(['all' => true, 'reason_category' => 'fired'])->assertStatus(422);
        $this->revoke(['deactivate' => true])->assertStatus(422)->assertJsonPath('error', 'invalid'); // no courses named
        $this->revoke(['enrollments' => [900], 'course_codes' => ['FED-CORE']])->assertStatus(422);
        $this->revoke(['enrollments' => [999999]])->assertStatus(422)->assertJsonPath('error', 'unknown_enrollment');
        $this->asConsole('POST', '/v1/console/students/dmz_nobody/revoke?as=manager@example.test', $body)->assertNotFound();
        $this->assertSame(0, EnrollmentRequest::count());
    }

    public function test_the_console_lists_a_students_enrollments(): void
    {
        $other = $this->register(42, 'Someone', 'Else', 'else@example.test')->json('dmz_student_id');
        $this->events([['id' => 'e9', 'type' => 'enrollment.created', 'occurred_at' => now()->toIso8601String(), 'payload' => [
            'dmz_student_id' => $other, 'lms_user_id' => 42, 'lms_enrollment_id' => 950, 'lms_course_id' => 2, 'company_id' => 'LNS', 'status' => 'active']]]);

        $mine = $this->asConsole('GET', "/v1/console/enrollments?student={$this->dmzId}")->assertOk()->json('data');
        $this->assertSame([900, 901, 902], array_column($mine, 'lms_enrollment_id'));
        $this->assertCount(4, $this->asConsole('GET', '/v1/console/enrollments')->json('data'));
    }

    /** User 2026-12-19: progress and the school's name on each enrollment, for Command Center. */
    public function test_enrollments_carry_progress_and_the_school_name(): void
    {
        $at = fn (int $min) => now()->subMinutes($min)->toIso8601String();
        $this->events([
            ['id' => 'p1', 'type' => 'enrollment.progress', 'occurred_at' => $at(10), 'payload' => ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'steps_completed' => 3, 'steps_total' => 8]],
            // An older count arriving late changes nothing.
            ['id' => 'p0', 'type' => 'enrollment.progress', 'occurred_at' => $at(20), 'payload' => ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'steps_completed' => 1, 'steps_total' => 8]],
            ['id' => 'p2', 'type' => 'enrollment.status_changed', 'occurred_at' => $at(5), 'payload' => ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 901, 'status' => 'completed', 'steps_completed' => 5, 'steps_total' => 6]],
        ]);
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            ['id' => 'bad', 'type' => 'enrollment.progress', 'occurred_at' => $at(1), 'payload' => ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'steps_completed' => 9, 'steps_total' => 8]],
        ]])->assertOk()->assertJsonPath('results.0.status', 'rejected');

        $rows = collect($this->asConsole('GET', "/v1/console/enrollments?student={$this->dmzId}")->assertOk()->json('data'))->keyBy('lms_enrollment_id');
        $this->assertSame([37, 3, 8], [$rows[900]['progress_pct'], $rows[900]['steps_completed'], $rows[900]['steps_total']]);
        $this->assertSame(100, $rows[901]['progress_pct'], 'a completed course is 100');
        $this->assertNull($rows[902]['progress_pct'], 'not reported yet');
        $this->assertSame($this->school->name, $rows[900]['school_name']);
    }

    /** User 2026-12-20: NexusLMS sends the percentage the student sees (play time); the step counts still come too. */
    public function test_the_percentage_from_nexuslms_wins_over_the_steps(): void
    {
        $at = fn (int $min) => now()->subMinutes($min)->toIso8601String();
        $this->events([
            ['id' => 'q1', 'type' => 'enrollment.progress', 'occurred_at' => $at(10), 'payload' => ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'steps_completed' => 3, 'steps_total' => 8, 'progress_pct' => 61]],
        ]);
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            ['id' => 'bad2', 'type' => 'enrollment.progress', 'occurred_at' => $at(1), 'payload' => ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'steps_completed' => 3, 'steps_total' => 8, 'progress_pct' => 101]],
        ]])->assertOk()->assertJsonPath('results.0.status', 'rejected');

        $rows = collect($this->asConsole('GET', "/v1/console/enrollments?student={$this->dmzId}")->assertOk()->json('data'))->keyBy('lms_enrollment_id');
        $this->assertSame([61, 3, 8], [$rows[900]['progress_pct'], $rows[900]['steps_completed'], $rows[900]['steps_total']]);
    }

    /** The whole trip on the Sun: console → inbox → NexusLMS → results; then NexusLMS's student.status. */
    public function test_a_revoke_with_deactivation_goes_to_nexuslms_and_its_answers_come_back(): void
    {
        $data = $this->revoke(['all' => true, 'deactivate' => true])->assertStatus(202)->json('data');
        $this->assertSame($data['receipt'], $this->revoke(['all' => true, 'deactivate' => true])->assertStatus(202)->json('data.receipt'), 'the same request again');
        $this->revoke(['all' => true])->assertStatus(409)->assertJsonPath('error', 'idempotency_conflict');

        // One item for this school: the two open courses (the cancelled one is left) and the login here only.
        $items = $this->signed('GET', '/v1/inbox')->assertOk()->json('items');
        $this->assertCount(1, $items);
        $lines = $items[0]['lines'];
        $this->assertSame([['enrollment_revoke', 900], ['enrollment_revoke', 901], ['student_status', null]],
            array_map(fn ($l) => [$l['type'], $l['lms_enrollment_id'] ?? null], $lines));
        $this->assertSame([41, false, 'Left the company', 'group_leader_request', 'manager@example.test', 'LEXaiNOVA'],
            [$lines[2]['lms_user_id'], $lines[2]['active'], $lines[2]['reason'], $lines[2]['reason_category'], $lines[2]['by'], $lines[2]['console']]);
        $this->assertSame([], $this->signed('GET', '/v1/inbox', [], ...$this->otherKey())->assertOk()->json('items'), 'nothing for the school outside the scope');

        // NexusLMS's answers, as it sends them.
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $items[0]['ref'], 'lines' => [
            ['index' => 0, 'status' => 'removed', 'lms_enrollment_id' => 900],
            ['index' => 1, 'status' => 'objection', 'lms_enrollment_id' => 901, 'message' => 'The student paid for this course (no EAN); it was not removed.'],
            ['index' => 2, 'status' => 'deactivated', 'lms_user_id' => 41, 'schools' => 4, 'changed' => 4],
        ]]]])->assertOk();
        $this->assertSame(0, Report::count(), 'no "refused enrollment" reports for these lines');

        $read = $this->asConsole('GET', "/v1/console/student-requests/{$data['receipt']}")->assertOk()->json('data');
        $this->assertSame(['completed', 'group_leader_request'], [$read['status'], $read['reason_category']]);
        $this->assertSame(['removed', 'objection', 'deactivated'], array_column(array_column($read['lines'], 'result'), 'status'));

        // NexusLMS reports the switch and the course; the console sees both.
        $this->events([
            ['id' => 's1', 'type' => 'student.status', 'occurred_at' => now()->toIso8601String(), 'payload' => [
                'dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'active' => false, 'source' => 'dmz', 'reason' => 'Left the company', 'category' => 'group_leader_request', 'by' => 'manager@example.test']],
            ['id' => 's0', 'type' => 'student.status', 'occurred_at' => now()->subHour()->toIso8601String(), 'payload' => [
                'dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'active' => true, 'source' => 'lms']],
            ['id' => 'c1', 'type' => 'enrollment.status_changed', 'occurred_at' => now()->toIso8601String(), 'payload' => [
                'dmz_student_id' => $this->dmzId, 'lms_user_id' => 41, 'lms_enrollment_id' => 900, 'status' => 'cancelled']],
        ]);
        $login = SchoolStudent::where('school_id', $this->school->id)->where('lms_user_id', 41)->sole();
        $this->assertFalse($login->active, 'an older status arriving late is kept out');

        $student = $this->asConsole('GET', "/v1/console/students/{$this->dmzId}")->assertOk()->json('data');
        $this->assertSame([[$this->school->uid, false, 'dmz', 'Left the company', 'group_leader_request']],
            array_map(fn ($l) => [$l['school'], $l['active'], $l['status_source'], $l['status_reason'], $l['status_category']], $student['logins']), 'only logins at schools in scope');
        $this->assertSame('cancelled', collect($student['enrollments'])->firstWhere('lms_enrollment_id', 900)['status']);
        $feed = collect($this->asConsole('GET', '/v1/console/feed')->json('items'))->where('type', 'student.status')->values();
        $this->assertCount(2, $feed);
        $this->assertSame(1, FeedItem::where('type', 'student.status')->whereJsonContains('data->active', false)->count());
    }

    public function test_a_console_reactivates_a_student(): void
    {
        $this->asConsole('POST', "/v1/console/students/{$this->dmzId}/activate?as=manager@example.test", ['format_version' => '1', 'request_id' => 'ACT-0001', 'reason' => '', 'reason_category' => 'other'])->assertStatus(422);
        $this->asConsole('POST', "/v1/console/students/{$this->dmzId}/activate?as=manager@example.test", ['format_version' => '1', 'request_id' => 'ACT-0001', 'reason' => 'Rehired', 'reason_category' => 'other'])->assertStatus(202);
        $line = $this->signed('GET', '/v1/inbox')->json('items.0.lines.0');
        $this->assertSame(['student_status', 41, true, 'Rehired'], [$line['type'], $line['lms_user_id'], $line['active'], $line['reason']]);
    }

    public function test_courses_named_by_code_and_a_deactivation_on_its_own(): void
    {
        $this->revoke(['course_codes' => ['fed-core', 'NOPE-1']])->assertStatus(422)->assertJsonPath('error', 'unknown_course')->assertJsonPath('course_codes', ['NOPE-1']);
        $this->revoke(['request_id' => 'REM-20261217-0001', 'course_codes' => ['fed-core']])->assertStatus(202);
        $lines = $this->signed('GET', '/v1/inbox')->json('items.0.lines');
        $this->assertSame([['enrollment_revoke', 900, 'FED-CORE']], array_map(fn ($l) => [$l['type'], $l['lms_enrollment_id'], $l['course_code']], $lines));

        $this->revoke(['request_id' => 'REM-20261217-0002', 'enrollments' => [], 'deactivate' => true, 'reason_category' => 'suspended_disciplinary'])->assertStatus(202);
        $lines = collect($this->signed('GET', '/v1/inbox')->json('items'))->pluck('lines')->last();
        $this->assertSame([['student_status', false, 'suspended_disciplinary']], array_map(fn ($l) => [$l['type'], $l['active'], $l['reason_category']], $lines));
    }

    public function test_a_console_finds_a_student_by_ean_or_email(): void
    {
        $this->register(42, 'Someone', 'Else', 'else@example.test');
        $this->assertSame([$this->dmzId], array_column($this->asConsole('GET', '/v1/console/students?ean=LNS000900')->assertOk()->json('data'), 'dmz_student_id'));
        $this->assertSame([$this->dmzId], array_column($this->asConsole('GET', '/v1/console/students?email=Rev.Student@example.test')->json('data'), 'dmz_student_id'));
        $this->assertSame([], $this->asConsole('GET', '/v1/console/students?ean=NOPE000001')->json('data'));
    }

    /** @return array{0: string, 1: string} */
    public function test_a_change_order_adds_courses_under_the_students_ean(): void
    {
        $this->signed('PUT', '/v1/catalog', ['catalog' => ['courses' => [
            ['id' => 2, 'title' => 'Fed Core', 'code' => 'FED-CORE'], ['id' => 5, 'title' => 'Level II', 'code' => 'AEA-L2-EN', 'language' => 'en'],
        ], 'packages' => [], 'fields' => [], 'groups' => []]])->assertOk();
        $cco = fn (array $body) => $this->asConsole('POST', "/v1/console/students/{$this->dmzId}/enroll?as=manager@example.test",
            $body + ['format_version' => '1', 'request_id' => 'CCO-20261218-0001', 'reason' => 'Add Level II', 'reason_category' => 'group_leader_request', 'ean' => 'lns000900', 'course_codes' => ['aea-l2-en']]);

        $this->asConsole('POST', "/v1/console/students/{$this->dmzId}/enroll?as=viewer@example.test", ['format_version' => '1'])->assertForbidden();
        $cco(['ean' => 'LNS999999'])->assertStatus(422)->assertJsonPath('error', 'unknown_ean');
        $cco(['course_codes' => ['AEA-L2', 'AEA-L2-EN']])->assertStatus(422)->assertJsonPath('error', 'unknown_course')->assertJsonPath('course_codes', ['AEA-L2']);

        $data = $cco([])->assertStatus(202)->assertJsonPath('data.ean', 'LNS000900')->json('data');
        $this->assertSame($data['receipt'], $cco([])->json('data.receipt'), 'the same CCO again');
        $item = $this->signed('GET', '/v1/inbox')->assertOk()->json('items.0');
        $line = $item['lines'][0];
        $this->assertSame(['enrollment_add', 5, 'AEA-L2-EN', 41, 'LNS000900', 'LNS', 'Add Level II', 'manager@example.test'],
            [$line['type'], $line['course_id'], $line['course_code'], $line['lms_user_id'], $line['ean'], $line['company_id'], $line['reason'], $line['by']]);
        $this->assertArrayNotHasKey('email', $line, 'the student has a login there');

        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'], 'lines' => [
            ['index' => 0, 'status' => 'enrolled', 'lms_enrollment_id' => 950, 'lms_user_id' => 41, 'warnings' => ['Locked until done: Level I.']],
        ]]]])->assertOk();
        $this->assertSame(0, Report::count());
        $read = $this->asConsole('GET', "/v1/console/student-requests/{$data['receipt']}")->assertOk()->json('data');
        $this->assertSame(['completed', 'enrolled', ['Locked until done: Level I.']], [$read['status'], $read['lines'][0]['result']['status'], $read['lines'][0]['result']['warnings']]);
        // NexusLMS's already_enrolled is accepted too (2026-12-22: it was missing and would have refused the whole results).
        $again = $cco(['request_id' => 'CCO-20261218-0002'])->assertStatus(202)->json('data');
        $item = collect($this->signed('GET', '/v1/inbox')->json('items'))->last();
        $this->signed('POST', '/v1/inbox/results', ['format_version' => '1', 'results' => [['ref' => $item['ref'], 'lines' => [
            ['index' => 0, 'status' => 'already_enrolled', 'lms_enrollment_id' => 950, 'lms_user_id' => 41, 'warnings' => ['The student is already enrolled in this course (active); no new run was made.']],
        ]]]])->assertOk();
        $this->assertSame(['completed', 'already_enrolled'], [$this->asConsole('GET', "/v1/console/student-requests/{$again['receipt']}")->json('data.status'),
            $this->asConsole('GET', "/v1/console/student-requests/{$again['receipt']}")->json('data.lines.0.result.status')]);
    }

    private function otherKey(): array
    {
        $issued = app(Keys::class)->issue(School::where('uid', '01abcdefghjkmnpqrstvwxyz02')->sole());

        return [$issued['key']->key_id, $issued['secret']];
    }
}
