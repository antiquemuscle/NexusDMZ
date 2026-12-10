<?php

namespace Tests\Feature;

use App\Models\Export;
use App\Models\RecordView;
use App\Models\User;
use Illuminate\Support\Facades\Hash;

/** The management and reporting dashboards (user, 2026-12-08). */
class DashboardsTest extends IntakeTestCase
{
    private string $dmzId;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dmzId = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
        $ev = fn ($id, $type, $p, $at = '2026-11-28T10:00:00Z') => ['id' => $id, 'type' => $type, 'occurred_at' => $at, 'payload' => $p + ['dmz_student_id' => $this->dmzId, 'lms_user_id' => 10]];
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [
            $ev('e1', 'group.joined', ['lms_group_id' => 5, 'group_name' => 'Harbor', 'company_id' => 'HARBOR']),
            $ev('e2', 'enrollment.created', ['lms_enrollment_id' => 77, 'lms_course_id' => 3, 'course_title' => 'TX All-Lines', 'course_code' => 'TXAL', 'company_id' => 'HARBOR', 'status' => 'active']),
            $ev('e3', 'question.answered', ['lms_enrollment_id' => 77, 'serial' => 'GCC-Q-1', 'version' => 2, 'correct' => true, 'seconds' => 14, 'kind' => 'exam']),
            $ev('e4', 'question.answered', ['lms_enrollment_id' => 77, 'serial' => 'GCC-Q-1', 'version' => 2, 'correct' => false, 'seconds' => 20, 'kind' => 'exam']),
            $ev('e5', 'enrollment.status_changed', ['lms_enrollment_id' => 77, 'status' => 'completed', 'final_score' => 88.5], '2026-11-28T11:00:00Z'),
        ]])->assertOk();
    }

    private function admin(string $role = 'manager'): User
    {
        return User::create(['name' => ucfirst($role), 'email' => "{$role}@example.com", 'password' => Hash::make('correct horse battery'), 'role' => $role]);
    }

    public function test_sign_in_lands_on_the_overview(): void
    {
        $this->admin();
        $this->post('/admin/login', ['email' => 'manager@example.com', 'password' => 'correct horse battery'])->assertRedirect('/admin');
        $this->get('/admin')->assertOk()->assertSee('Overview')->assertSee('Test School')->assertSee('Events received per day')->assertSee('Needs attention');
    }

    public function test_reports_show_and_export_with_a_record(): void
    {
        $this->actingAs($this->admin());
        $this->get('/admin/reports?report=enrollments')->assertOk()->assertSee('TX All-Lines')->assertSee($this->dmzId);
        $this->get('/admin/reports?report=completions&company=HARBOR')->assertOk()->assertSee('TX All-Lines');
        $this->get('/admin/reports?report=completions&company=OTHER')->assertOk()->assertSee('Nothing matches');
        $this->get('/admin/reports?report=students')->assertOk()->assertSee('Reyes');
        $this->get('/admin/reports?report=questions')->assertOk()->assertSee('GCC-Q-1')->assertSee('50.0');

        $res = $this->get('/admin/reports/export?report=enrollments&company=HARBOR')->assertOk();
        $csv = $res->getContent();
        $this->assertStringContainsString('TX All-Lines', $csv);
        $export = Export::sole();
        $this->assertSame(hash('sha256', $csv), $export->sha256);
        $this->assertSame(1, $export->rows);
        $this->assertSame(['company' => 'HARBOR'], $export->filters);
        $res->assertHeader('X-NexusDMZ-SHA256', $export->sha256);
        $this->get('/admin/exports')->assertOk()->assertSee($export->sha256);
    }

    public function test_opening_a_student_record_is_recorded_and_shown(): void
    {
        $this->actingAs($this->admin());
        $this->get("/admin/people/{$this->dmzId}")->assertOk()->assertSee('Dana Reyes')->assertSee('Harbor')->assertSee('exam: 1/2')->assertSee('manager@example.com')->assertSee('Purge');
        $this->assertSame(1, RecordView::where('dmz_id', $this->dmzId)->count());
        $this->get('/admin/oversight')->assertOk()->assertSee($this->dmzId)->assertSee('Data by school');
    }

    public function test_an_auditor_reads_everything_and_changes_nothing(): void
    {
        $this->actingAs($auditor = $this->admin('auditor'));
        $this->assertSame('C-L2', $auditor->level, 'the old auditor role is Client Tier 2, read-only');
        foreach (['/admin', '/admin/reports', '/admin/oversight', '/admin/schools', "/admin/schools/{$this->school->id}", '/admin/consoles', '/admin/audit', "/admin/people/{$this->dmzId}"] as $page) {
            $this->get($page)->assertOk();
        }
        $this->get('/admin/schools')->assertDontSee('Connect a school');
        $this->get("/admin/people/{$this->dmzId}")->assertDontSee('Type the DMZ ID to confirm');
        $this->get('/admin/reports/export?report=students')->assertOk(); // an export is a read, and it's recorded
        $this->assertSame(1, Export::count());

        $this->post('/admin/schools', ['uid' => '01abcdefghjkmnpqrstvwxyz09', 'name' => 'X'])->assertForbidden();
        $this->post("/admin/schools/{$this->school->id}/keys", ['label' => 'x'])->assertForbidden();
        $this->post("/admin/people/{$this->dmzId}/purge", ['reason' => 'Privacy request', 'confirm' => $this->dmzId])->assertForbidden();
        $this->post('/admin/consoles', ['name' => 'X'])->assertForbidden();
        $this->assertDatabaseHas('people', ['dmz_id' => $this->dmzId]);

        // Their own password and signing out still work.
        $this->post('/admin/password', [])->assertSessionHasErrors();
        $this->post('/admin/logout')->assertRedirect('/admin/login');
    }

    public function test_invite_takes_a_role_and_a_reinvite_keeps_it(): void
    {
        $this->artisan('dmz:admin:invite', ['email' => 'reg@example.com', 'name' => 'Regulator', '--role' => 'auditor'])->assertSuccessful();
        $this->assertSame('auditor', User::where('email', 'reg@example.com')->value('role'));
        $this->artisan('dmz:admin:invite', ['email' => 'reg@example.com', 'name' => 'Regulator'])->assertSuccessful();
        $this->assertSame('auditor', User::where('email', 'reg@example.com')->value('role'));
        $this->artisan('dmz:admin:invite', ['email' => 'x@example.com', 'name' => 'X', '--role' => 'boss'])->assertFailed();
    }
}
