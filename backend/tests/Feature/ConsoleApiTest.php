<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\FeedItem;
use App\Models\Permission;
use App\Models\Person;
use App\Services\Keys;
use App\Services\Purge;
use App\Support\Signature;
use Illuminate\Testing\TestResponse;

/**
 * The console read API (docs/api/console.md): signed console requests, the
 * feed, scopes by school and company, independent students' permission,
 * question content, and the who-sees-what rules.
 *
 * Four students: A (Harbor), B (Acme), C (independent, gave Harbor
 * permission), D (independent, no permission).
 */
class ConsoleApiTest extends IntakeTestCase
{
    /** @var array<string, string> letter => DMZ student ID */
    private array $ids = [];

    protected function setUp(): void
    {
        parent::setUp();
        $people = ['A' => [101, 'Ana', '7135550101', 'HARBOR', 11], 'B' => [102, 'Ben', '7135550102', 'ACME', 12], 'C' => [103, 'Cal', '7135550103', null, null], 'D' => [104, 'Dee', '7135550104', null, null]];
        $events = [];
        foreach ($people as $letter => [$user, $first, $phone, $company, $group]) {
            $id = $this->register($user, $first, 'Tester', strtolower($first).'@example.com', [$phone])->json('dmz_student_id');
            $this->ids[$letter] = $id;
            $student = ['dmz_student_id' => $id, 'lms_user_id' => $user];
            if ($group) {
                $events[] = ['id' => "g{$user}", 'type' => 'group.joined', 'occurred_at' => '2026-11-28T09:00:00Z', 'payload' => $student + ['lms_group_id' => $group, 'group_name' => ucfirst(strtolower($company)), 'company_id' => $company]];
            }
            $events[] = ['id' => "e{$user}", 'type' => 'enrollment.created', 'occurred_at' => '2026-11-28T09:30:00Z', 'payload' => $student + ['lms_enrollment_id' => $user * 10, 'lms_course_id' => 3, 'course_code' => 'TX-AL-101', 'course_title' => 'TX All-Lines', 'company_id' => $company, 'status' => 'active', 'expires_at' => '2027-05-27T04:30:00-05:00']];
            $events[] = ['id' => "a{$user}", 'type' => 'question.answered', 'occurred_at' => '2026-11-28T10:00:00Z', 'payload' => $student + ['lms_enrollment_id' => $user * 10, 'serial' => 'GCC-Q-1', 'version' => 1, 'correct' => $user % 2 === 1, 'seconds' => 20, 'kind' => 'exam']];
        }
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => $events])->assertOk();
        $this->signed('PUT', '/v1/bank/questions', ['format_version' => '1', 'questions' => [
            ['serial' => 'GCC-Q-1', 'version' => 1, 'concentration_code' => 'POL', 'content' => ['type' => 'multichoice', 'text' => 'Which page?']],
        ]])->assertOk();
        Company::create(['company_id' => 'HARBOR', 'name' => 'Harbor Insurance']);
        Company::create(['company_id' => 'ACME', 'name' => 'Acme Adjusting']);
        Permission::create(['person_id' => Person::where('dmz_id', $this->ids['C'])->value('id'), 'company_id' => 'HARBOR', 'granted_at' => now()]);
    }

    /** @return array{0: Console, 1: string, 2: string} a console with these scopes, its key id and secret */
    private function console(string $name, array $scopes, bool $managesAccess = false): array
    {
        $console = Console::create(['name' => $name, 'manages_access' => $managesAccess]);
        foreach ($scopes as $scope) {
            ConsoleScope::create(['console_id' => $console->id] + $scope);
        }
        $issued = app(Keys::class)->issueConsole($console);

        return [$console, $issued['key']->key_id, $issued['secret']];
    }

    /** A request signed as a console signs it: the path with its query string. */
    private function asConsole(array $key, string $method, string $uri, array $body = [], ?string $signUri = null): TestResponse
    {
        $json = $method === 'GET' || $method === 'DELETE' ? '' : json_encode($body);
        $headers = Signature::headers($key[1], $key[2], $method, $signUri ?? $uri, $json);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call($method, $uri, [], [], [], $server, $json);
    }

    /** @return list<string> the letters of the students named in a list of DMZ IDs */
    private function letters(array $dmzIds): array
    {
        $letters = array_values(array_unique(array_map(fn ($id) => array_search($id, $this->ids, true), array_filter($dmzIds))));
        sort($letters);

        return $letters;
    }

    public function test_console_requests_must_be_signed_with_a_console_key_over_the_query_too(): void
    {
        $key = $this->console('LEXaiNOVA', [['school_id' => null]]);

        $this->getJson('/v1/console/ping')->assertStatus(401)->assertJsonPath('error', 'unsigned');
        // A school key is not a console key.
        $this->asConsole([null, $this->keyId, $this->secret], 'GET', '/v1/console/ping')->assertStatus(401)->assertJsonPath('error', 'unknown_key');
        // The query string is signed: changing it breaks the signature.
        $this->asConsole($key, 'GET', '/v1/console/feed?after=5', signUri: '/v1/console/feed?after=0')->assertStatus(401)->assertJsonPath('error', 'bad_signature');

        $this->asConsole($key, 'GET', '/v1/console/ping')->assertOk()
            ->assertJsonPath('format_version', '1')->assertJsonPath('console', 'LEXaiNOVA')->assertJsonPath('scopes.0.school', null);

        app(Keys::class)->revokeConsole($key[0]->keys()->first());
        $this->asConsole($key, 'GET', '/v1/console/ping')->assertStatus(401)->assertJsonPath('error', 'unknown_key');
    }

    public function test_the_feed_gives_everything_since_a_position_within_the_consoles_scope(): void
    {
        $all = $this->console('Everything', [['school_id' => $this->school->id]]);
        $harbor = $this->console('Harbor only', [['company_id' => 'HARBOR']]);

        $feed = $this->asConsole($all, 'GET', '/v1/console/feed?after=0')->assertOk()->json();
        $this->assertSame(['A', 'B', 'C', 'D'], $this->letters(array_column($feed['items'], 'dmz_student_id')));
        $positions = array_column($feed['items'], 'position');
        $this->assertSame($positions, collect($positions)->sort()->values()->all(), 'oldest first');
        $this->assertFalse($feed['more']);
        $first = $feed['items'][0];
        $this->assertSame(['student.updated', $this->school->uid], [$first['type'], $first['school']]);
        $this->assertSame(['+17135550101'], $first['data']['phones']);
        $answered = collect($feed['items'])->firstWhere('type', 'question.answered');
        $this->assertArrayNotHasKey('lms_user_id', $answered['data']);
        $this->assertSame('2027-05-27T09:30:00Z', collect($feed['items'])->firstWhere('type', 'enrollment.created')['data']['expires_at']);

        // Harbor sees Harbor's student, and the independent who gave Harbor permission.
        $this->assertSame(['A', 'C'], $this->letters(array_column($this->asConsole($harbor, 'GET', '/v1/console/feed')->json('items'), 'dmz_student_id')));

        // Pages, then nothing new: the position holds at the newest.
        $page = $this->asConsole($all, 'GET', '/v1/console/feed?after=0&limit=3')->json();
        $this->assertCount(3, $page['items']);
        $this->assertTrue($page['more']);
        $this->assertSame($page['items'][2]['position'], $page['position']);
        $end = $this->asConsole($all, 'GET', "/v1/console/feed?after={$feed['position']}")->json();
        $this->assertSame([], $end['items']);
        $this->assertSame($feed['position'], $end['position']);

        // Asking from beyond the end gives the current position (to start after loading the lists).
        $this->assertSame($feed['position'], $this->asConsole($all, 'GET', '/v1/console/feed?after=999999999999')->json('position'));

        // A purge: the student's rows leave the feed, and every console is told.
        app(Purge::class)->person($this->ids['A'], 'privacy request');
        $after = $this->asConsole($harbor, 'GET', "/v1/console/feed?after={$feed['position']}")->json('items');
        $this->assertSame([['student.purged', $this->ids['A']]], array_map(fn ($i) => [$i['type'], $i['dmz_student_id']], $after));
        $this->assertSame(0, FeedItem::where('dmz_id', $this->ids['A'])->where('type', '!=', 'student.purged')->count());
    }

    public function test_lists_and_lookups_follow_the_scope_and_withdrawn_permission(): void
    {
        $harbor = $this->console('Harbor only', [['company_id' => 'HARBOR']]);

        $this->assertSame(['A', 'C'], $this->letters(array_column($this->asConsole($harbor, 'GET', '/v1/console/students')->json('data'), 'dmz_student_id')));
        $this->assertSame(['A', 'C'], $this->letters(array_column($this->asConsole($harbor, 'GET', '/v1/console/enrollments')->json('data'), 'dmz_student_id')));
        $this->assertSame(['A', 'C'], $this->letters(array_column($this->asConsole($harbor, 'GET', '/v1/console/answers')->json('data'), 'dmz_student_id')));
        $this->assertSame(['HARBOR'], array_column($this->asConsole($harbor, 'GET', '/v1/console/groups')->json('data'), 'company_id'));

        $a = $this->asConsole($harbor, 'GET', "/v1/console/students/{$this->ids['A']}")->assertOk()->json('data');
        $this->assertSame('Ana', $a['first_name']);
        $this->assertSame('HARBOR', $a['groups'][0]['company_id']);
        $this->assertSame(['TX-AL-101', 'active'], [$a['enrollments'][0]['course']['code'], $a['enrollments'][0]['history'][0]['status']]);
        $this->asConsole($harbor, 'GET', "/v1/console/students/{$this->ids['D']}")->assertNotFound();

        // C withdraws permission: Harbor no longer sees them.
        Permission::query()->update(['withdrawn_at' => now()]);
        $this->asConsole($harbor, 'GET', "/v1/console/students/{$this->ids['C']}")->assertNotFound();
        $this->assertSame(['A'], $this->letters(array_column($this->asConsole($harbor, 'GET', '/v1/console/students')->json('data'), 'dmz_student_id')));

        // Paging by id.
        $all = $this->console('Everything', [['school_id' => null]]);
        $page = $this->asConsole($all, 'GET', '/v1/console/students?limit=3')->json();
        $this->assertCount(3, $page['data']);
        $this->assertNotNull($page['next']);
        $this->assertCount(1, $this->asConsole($all, 'GET', "/v1/console/students?after={$page['next']}")->json('data'));

        // A student with no enrollment or group yet: seen by a whole-school scope, not by a company's.
        $this->register(105, 'Eve', 'Tester', 'eve@example.com', ['7135550105']);
        $this->assertCount(5, $this->asConsole($all, 'GET', '/v1/console/students')->json('data'));
        $this->assertSame(['A'], $this->letters(array_column($this->asConsole($harbor, 'GET', '/v1/console/students')->json('data'), 'dmz_student_id')));

        // A console with no scope sees nothing.
        $none = $this->console('Nothing yet', []);
        $this->assertSame([], $this->asConsole($none, 'GET', '/v1/console/students')->json('data'));
        $this->assertSame([], $this->asConsole($none, 'GET', '/v1/console/feed')->json('items'));
    }

    public function test_question_content_only_where_allowed(): void
    {
        $plain = $this->console('Plain', [['school_id' => null]]);
        $privileged = $this->console('Privileged', [['school_id' => $this->school->id, 'see_questions' => true]]);

        $this->asConsole($plain, 'GET', '/v1/console/questions')->assertForbidden()->assertJsonPath('error', 'questions_not_allowed');
        $q = $this->asConsole($privileged, 'GET', '/v1/console/questions?serial=GCC-Q-1')->assertOk()->json('data.0');
        $this->assertSame(['GCC-Q-1', 1, 'Which page?'], [$q['serial'], $q['current_version'], $q['versions'][0]['content']['text']]);
    }

    public function test_who_sees_what_rules_are_held_here_and_narrow_a_request(): void
    {
        $reader = $this->console('Reader', [['school_id' => null, 'see_questions' => true]]);
        $lex = $this->console('LEXaiNOVA', [['school_id' => null, 'see_questions' => true]], managesAccess: true);
        $rule = ['format_version' => '1', 'companies' => ['ACME'], 'see_questions' => false, 'changed_by' => 'admin@lex.example'];

        $this->asConsole($reader, 'PUT', '/v1/console/access/manager@acme.example', $rule)->assertForbidden()->assertJsonPath('error', 'access_not_managed');
        $this->asConsole($lex, 'PUT', '/v1/console/access/Manager@Acme.example', $rule)->assertOk()
            ->assertJsonPath('data.user', 'manager@acme.example')->assertJsonPath('data.companies', ['ACME'])->assertJsonPath('data.updated_by', 'admin@lex.example');
        $this->assertDatabaseHas('audit_log', ['action' => 'access_rule_saved', 'actor' => 'console LEXaiNOVA for admin@lex.example']);

        // The same rule applies in every console.
        foreach ([$reader, $lex] as $console) {
            $this->assertSame(['B'], $this->letters(array_column($this->asConsole($console, 'GET', '/v1/console/students?as=manager@acme.example')->json('data'), 'dmz_student_id')));
            $this->asConsole($console, 'GET', '/v1/console/questions?as=manager@acme.example')->assertForbidden();
        }
        $this->assertSame(['ACME'], array_column($this->asConsole($reader, 'GET', '/v1/console/companies?as=manager@acme.example')->json('data'), 'company_id'));
        $this->asConsole($reader, 'GET', '/v1/console/feed?as=nobody@example.com')->assertForbidden()->assertJsonPath('error', 'no_access_rule');
        $this->assertCount(1, $this->asConsole($reader, 'GET', '/v1/console/access')->json('data'));

        $this->asConsole($lex, 'DELETE', '/v1/console/access/manager@acme.example?changed_by=admin@lex.example')->assertOk();
        $this->asConsole($reader, 'GET', '/v1/console/students?as=manager@acme.example')->assertForbidden();
    }

    /** NexusLMS intent/34 stage 5: consent per course decides what other companies see. */
    public function test_a_shared_course_shows_to_the_students_employers_and_an_unshared_one_does_not(): void
    {
        $id = $this->register(106, 'Fay', 'Tester', 'fay@example.com', ['7135550106'])->json('dmz_student_id');
        $f = ['dmz_student_id' => $id, 'lms_user_id' => 106];
        $course = fn (int $n, ?string $company, ?string $ean) => ['id' => "f{$n}", 'type' => 'enrollment.created', 'occurred_at' => '2026-12-10T09:00:00Z',
            'payload' => $f + ['lms_enrollment_id' => $n, 'lms_course_id' => $n, 'course_code' => "C{$n}", 'course_title' => "Course {$n}", 'company_id' => $company, 'ean' => $ean, 'status' => 'active', 'shared' => false]];
        // Harbor's EAN course, Acme's EAN course and a RETAIL one, all from a school that asks for consent.
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [$course(1061, 'HARBOR', 'EANH1'), $course(1062, 'ACME', 'EANA1'), $course(1063, null, null)]])->assertOk();
        // An old person-wide permission does not open courses whose school asks per course.
        Permission::create(['person_id' => Person::where('dmz_id', $id)->value('id'), 'company_id' => 'HARBOR', 'granted_at' => now()]);
        $harbor = $this->console('Harbor only', [['company_id' => 'HARBOR']]);
        $acme = $this->console('Acme only', [['company_id' => 'ACME']]);
        $seen = fn (array $key) => collect($this->asConsole($key, 'GET', '/v1/console/enrollments')->json('data'))
            ->where('dmz_student_id', $id)->pluck('course.code')->sort()->values()->all();

        $this->assertSame(['C1061'], $seen($harbor), 'its own EAN course only');
        $this->assertSame(['C1062'], $seen($acme));

        $share = fn (int $n, bool $on, string $at) => $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            ['id' => "s{$n}-{$at}", 'type' => 'enrollment.sharing_changed', 'occurred_at' => $at, 'payload' => $f + ['lms_enrollment_id' => $n, 'shared' => $on, 'agreement_version' => 1]],
        ]])->assertOk();
        $share(1063, true, '2026-12-10T10:00:00Z');
        $this->assertSame(['C1061', 'C1063'], $seen($harbor), 'the shared RETAIL course, to both employers');
        $this->assertSame(['C1062', 'C1063'], $seen($acme));
        $share(1062, true, '2026-12-10T10:01:00Z');
        $this->assertSame(['C1061', 'C1062', 'C1063'], $seen($harbor), 'another company\'s EAN course once shared');
        $this->assertTrue(collect($this->asConsole($harbor, 'GET', '/v1/console/enrollments')->json('data'))->firstWhere('course.code', 'C1063')['shared']);

        // Revoked; a late older "share" changes nothing.
        $share(1063, false, '2026-12-10T11:00:00Z');
        $share(1063, true, '2026-12-10T10:30:00Z');
        $this->assertSame(['C1061', 'C1062'], $seen($harbor));
        // A company the student has no tie to sees nothing.
        Company::create(['company_id' => 'OTHER', 'name' => 'Other Co']);
        $other = $this->console('Other only', [['company_id' => 'OTHER']]);
        $this->assertSame([], $seen($other));
    }

    public function test_certificates_follow_their_course_and_licenses_show_to_employers_only_when_shared(): void
    {
        $id = $this->register(107, 'Gus', 'Tester', 'gus@example.com', ['7135550107'])->json('dmz_student_id');
        $f = ['dmz_student_id' => $id, 'lms_user_id' => 107];
        $ev = fn (string $key, string $type, string $at, array $p) => ['id' => $key, 'type' => $type, 'occurred_at' => $at, 'payload' => $f + $p];
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            $ev('g1', 'enrollment.created', '2026-12-14T09:00:00Z', ['lms_enrollment_id' => 1071, 'lms_course_id' => 1, 'course_code' => 'C1071', 'company_id' => 'HARBOR', 'ean' => 'EANH7', 'status' => 'completed', 'shared' => false]),
            $ev('g2', 'enrollment.created', '2026-12-14T09:00:00Z', ['lms_enrollment_id' => 1072, 'lms_course_id' => 2, 'course_code' => 'C1072', 'company_id' => null, 'ean' => null, 'status' => 'completed', 'shared' => false]),
            $ev('g3', 'certificate.changed', '2026-12-14T09:05:00Z', ['lms_certificate_id' => 501, 'lms_enrollment_id' => 1071, 'number' => 'CERT-501', 'issued_at' => '2026-12-14T09:05:00Z']),
            $ev('g4', 'certificate.changed', '2026-12-14T09:06:00Z', ['lms_certificate_id' => 502, 'lms_enrollment_id' => 1072, 'number' => 'CERT-502', 'issued_at' => '2026-12-14T09:06:00Z']),
            $ev('g5', 'license.changed', '2026-12-14T09:07:00Z', ['lms_license_id' => 31, 'state' => 'TX', 'number' => 'L-31', 'expires_on' => '2028-01-31', 'is_home' => true, 'shared' => false]),
        ]])->assertOk();
        $harbor = $this->console('Harbor only', [['company_id' => 'HARBOR']]);
        $student = fn () => $this->asConsole($harbor, 'GET', "/v1/console/students/{$id}")->assertOk()->json('data');

        // The company's own course comes with its certificate; the student's own course and license stay hidden.
        $this->assertSame(['C1071'], array_column(array_column($student()['enrollments'], 'course'), 'code'));
        $this->assertSame('CERT-501', $student()['enrollments'][0]['certificates'][0]['number']);
        $this->assertSame([], $student()['licenses']);

        // Shared: the RETAIL course with its certificate, and the license.
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            $ev('g6', 'enrollment.sharing_changed', '2026-12-14T10:00:00Z', ['lms_enrollment_id' => 1072, 'shared' => true, 'agreement_version' => 2]),
            $ev('g7', 'license.changed', '2026-12-14T10:00:00Z', ['lms_license_id' => 31, 'state' => 'TX', 'number' => 'L-31', 'expires_on' => '2028-01-31', 'is_home' => true, 'shared' => true, 'agreement_version' => 2]),
        ]])->assertOk();
        $data = $student();
        $this->assertSame('CERT-502', collect($data['enrollments'])->firstWhere('course.code', 'C1072')['certificates'][0]['number']);
        $this->assertSame([['TX', 'L-31']], array_map(fn ($l) => [$l['state'], $l['number']], $data['licenses']));
        $feed = collect($this->asConsole($harbor, 'GET', '/v1/console/feed')->json('items'));
        $this->assertTrue($feed->contains(fn ($i) => $i['type'] === 'license.changed' && ($i['data']['number'] ?? null) === 'L-31'));
        $this->assertTrue($feed->contains(fn ($i) => $i['type'] === 'certificate.changed' && $i['data']['number'] === 'CERT-502'));

        // Unshared: gone from the read; the feed tells the employer only its ID, and no longer shows the number.
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            $ev('g8', 'license.changed', '2026-12-14T11:00:00Z', ['lms_license_id' => 31, 'state' => 'TX', 'number' => 'L-31', 'is_home' => true, 'shared' => false]),
        ]])->assertOk();
        $this->assertSame([], $student()['licenses']);
        $feed = collect($this->asConsole($harbor, 'GET', '/v1/console/feed')->json('items'))->where('type', 'license.changed');
        $this->assertNotEmpty($feed);
        $this->assertTrue($feed->every(fn ($i) => $i['data'] == ['lms_license_id' => 31, 'withdrawn' => true]), 'only withdrawals, with no number');

        // A company with no tie to the student sees none of it.
        Company::create(['company_id' => 'OTHER', 'name' => 'Other Co']);
        $other = $this->console('Other only', [['company_id' => 'OTHER']]);
        $this->asConsole($other, 'GET', "/v1/console/students/{$id}")->assertNotFound();
    }
}
