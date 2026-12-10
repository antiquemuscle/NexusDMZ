<?php

namespace Tests\Feature;

use App\Models\Answer;
use App\Models\Enrollment;
use App\Models\Event;
use App\Models\GroupMembership;
use App\Models\Person;
use App\Models\Question;
use App\Services\Purge;

/** Events: stored once, checked, turned into tables; the purge (decision 27). */
class EventsTest extends IntakeTestCase
{
    private string $dmzId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dmzId = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
    }

    private function send(array $events)
    {
        return $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => $events]);
    }

    private function event(string $id, string $type, array $payload, string $at = '2026-11-28T10:00:00Z'): array
    {
        return ['id' => $id, 'type' => $type, 'occurred_at' => $at, 'payload' => $payload + ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 10]];
    }

    public function test_events_are_stored_once_and_projected(): void
    {
        $batch = [
            $this->event('e1', 'group.joined', ['lms_group_id' => 5, 'group_name' => 'Harbor', 'company_id' => 'HARBOR']),
            $this->event('e2', 'enrollment.created', ['lms_enrollment_id' => 77, 'lms_course_id' => 3, 'course_title' => 'TX All-Lines', 'company_id' => 'HARBOR', 'status' => 'active']),
            $this->event('e3', 'question.answered', ['lms_enrollment_id' => 77, 'serial' => 'GCC-Q-1', 'version' => 2, 'correct' => true, 'seconds' => 14, 'kind' => 'exam'], '2026-11-28T10:05:00Z'),
            $this->event('e4', 'enrollment.status_changed', ['lms_enrollment_id' => 77, 'status' => 'completed', 'final_score' => 88.5], '2026-11-28T11:00:00Z'),
        ];
        $this->send($batch)->assertOk()->assertJsonPath('results.0.status', 'accepted')->assertJsonPath('results.3.status', 'accepted');
        // Again: duplicates, nothing changes.
        $this->send($batch)->assertOk()->assertJsonPath('results.0.status', 'duplicate');

        $this->assertSame(4, Event::count());
        $this->assertSame(4, Event::whereNotNull('projected_at')->count());
        $enrollment = Enrollment::sole();
        $this->assertSame('completed', $enrollment->status);
        $this->assertSame('88.50', $enrollment->final_score);
        $this->assertSame('HARBOR', $enrollment->company_id);
        $this->assertSame(1, Answer::where('serial', 'GCC-Q-1')->where('version', 2)->where('correct', true)->count());
        $this->assertSame(1, GroupMembership::whereNull('left_at')->count());
    }

    public function test_the_ean_comes_with_the_enrollment_and_none_is_retail(): void
    {
        // User 2026-12-10: the EAN is set when the order gives it (after creation) and never cleared.
        $this->send([
            $this->event('e1', 'enrollment.created', ['lms_enrollment_id' => 77, 'lms_course_id' => 3, 'status' => 'active', 'ean' => null], '2026-11-28T09:00:00Z'),
        ])->assertOk();
        $this->assertNull(Enrollment::sole()->ean, 'RETAIL');
        $this->send([
            $this->event('e2', 'enrollment.status_changed', ['lms_enrollment_id' => 77, 'status' => 'active', 'ean' => 'EANTEST0001'], '2026-11-28T09:00:01Z'),
            $this->event('e3', 'enrollment.status_changed', ['lms_enrollment_id' => 77, 'status' => 'completed', 'ean' => null], '2026-11-28T10:00:00Z'),
        ])->assertOk();
        $this->assertSame(['EANTEST0001', 'completed'], [Enrollment::sole()->ean, Enrollment::sole()->status]);
    }

    public function test_an_older_status_never_overwrites_a_newer_one(): void
    {
        $this->send([
            $this->event('e1', 'enrollment.created', ['lms_enrollment_id' => 77, 'lms_course_id' => 3, 'status' => 'active'], '2026-11-28T09:00:00Z'),
            $this->event('e2', 'enrollment.status_changed', ['lms_enrollment_id' => 77, 'status' => 'completed'], '2026-11-28T12:00:00Z'),
        ]);
        $this->send([$this->event('e3', 'enrollment.status_changed', ['lms_enrollment_id' => 77, 'status' => 'in_progress'], '2026-11-28T10:00:00Z')]);
        $this->assertSame('completed', Enrollment::sole()->status);
    }

    public function test_bad_events_are_rejected_one_by_one(): void
    {
        $this->send([
            $this->event('ok', 'group.joined', ['lms_group_id' => 5, 'group_name' => 'Harbor']),
            ['id' => 'x1', 'type' => 'student.secrets', 'occurred_at' => '2026-11-28T10:00:00Z', 'payload' => ['a' => 1]],
            $this->event('x2', 'question.answered', ['serial' => 'S', 'version' => 1, 'correct' => true, 'kind' => 'exam', 'identity_answers' => ['mother' => 'x']]),
            $this->event('x3', 'question.answered', ['serial' => 'S', 'correct' => true, 'kind' => 'exam']),
        ])->assertOk()
            ->assertJsonPath('results.0.status', 'accepted')
            ->assertJsonPath('results.1.reason', 'unknown_type')
            ->assertJsonPath('results.2.reason', 'forbidden_field')
            ->assertJsonPath('results.3.reason', 'invalid_payload');
        $this->assertSame(1, Event::count());
        $this->signed('POST', '/v1/events', ['format_version' => '9', 'events' => [$this->event('a', 'group.left', ['lms_group_id' => 5])]])
            ->assertStatus(422)->assertJsonPath('error', 'format_unsupported');
    }

    public function test_joining_a_group_closes_the_last_one(): void
    {
        $this->send([
            $this->event('e1', 'group.joined', ['lms_group_id' => 5, 'group_name' => 'Harbor'], '2026-11-01T00:00:00Z'),
            $this->event('e2', 'group.joined', ['lms_group_id' => 6, 'group_name' => 'Bayou'], '2026-11-20T00:00:00Z'),
        ]);
        $this->assertSame(2, GroupMembership::count());
        $this->assertSame(1, GroupMembership::whereNull('left_at')->count());
    }

    public function test_the_bank_keeps_each_version(): void
    {
        $q = ['serial' => 'GCC-Q-1', 'objective_code' => 'POL-01', 'content' => ['type' => 'bool', 'text' => 'One', 'answer' => true]];
        $this->signed('PUT', '/v1/bank/questions', ['format_version' => '1', 'questions' => [$q + ['version' => 1]]])->assertOk()->assertJsonPath('new_versions', 1);
        $this->signed('PUT', '/v1/bank/questions', ['format_version' => '1', 'questions' => [$q + ['version' => 1]]])->assertJsonPath('new_versions', 0);
        $this->signed('PUT', '/v1/bank/questions', ['format_version' => '1', 'questions' => [['version' => 2, 'content' => ['type' => 'bool', 'text' => 'Two']] + $q]])->assertJsonPath('new_versions', 1);
        $this->assertSame(2, Question::sole()->current_version);
    }

    public function test_a_purge_removes_the_person_and_their_records(): void
    {
        $this->send([
            $this->event('e1', 'enrollment.created', ['lms_enrollment_id' => 77, 'lms_course_id' => 3, 'status' => 'active']),
            $this->event('e2', 'question.answered', ['serial' => 'S', 'version' => 1, 'correct' => false, 'kind' => 'practice']),
        ]);
        app(Purge::class)->person($this->dmzId, 'Privacy request');
        $this->assertSame(0, Person::count());
        $this->assertSame(0, Event::count());
        $this->assertSame(0, Enrollment::count());
        $this->assertSame(0, Answer::count());
        $this->assertDatabaseHas('audit_log', ['action' => 'person_purged', 'subject' => "person {$this->dmzId}"]);
    }
}
