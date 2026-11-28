<?php

namespace Tests\Feature;

use App\Models\User;
use Illuminate\Support\Facades\Hash;

class AdminPagesTest extends IntakeTestCase
{
    public function test_pages_need_a_sign_in(): void
    {
        $this->get('/admin/schools')->assertRedirect('/admin/login');
        $this->get('/admin/login')->assertOk()->assertSee('NexusDMZ');
    }

    public function test_an_admin_connects_a_school_issues_a_key_and_purges(): void
    {
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('correct horse battery')]);
        $this->post('/admin/login', ['email' => 'admin@example.com', 'password' => 'wrong'])->assertSessionHasErrors('email');
        $this->post('/admin/login', ['email' => 'admin@example.com', 'password' => 'correct horse battery'])->assertRedirect('/admin/schools');

        $this->get('/admin/schools')->assertOk()->assertSee('Test School');
        $this->post('/admin/schools', ['uid' => 'bad', 'name' => 'X'])->assertSessionHasErrors('uid');
        $this->post('/admin/schools', ['uid' => '01abcdefghjkmnpqrstvwxyz09', 'name' => 'Gulf Coast'])->assertRedirect();
        $school = \App\Models\School::where('uid', '01abcdefghjkmnpqrstvwxyz09')->sole();

        $this->post("/admin/schools/{$school->id}/keys", ['label' => 'dev'])->assertSessionHas('new_key');
        $this->get("/admin/schools/{$school->id}")->assertOk()->assertSee('dev');

        $dmzId = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
        $this->actingAs($admin)->get('/admin/people?q=dana')->assertOk()->assertSee($dmzId);
        $this->get("/admin/people/{$dmzId}")->assertOk()->assertSee('Dana Reyes');
        $this->post("/admin/people/{$dmzId}/purge", ['reason' => 'Privacy request', 'confirm' => 'wrong'])->assertSessionHasErrors('confirm');
        $this->post("/admin/people/{$dmzId}/purge", ['reason' => 'Privacy request', 'confirm' => $dmzId])->assertRedirect('/admin/people');
        $this->get('/admin/audit')->assertOk()->assertSee('person_purged')->assertSee('school_key_issued');
    }
}
