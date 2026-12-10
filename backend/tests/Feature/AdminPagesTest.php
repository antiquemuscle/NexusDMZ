<?php

namespace Tests\Feature;

use App\Models\Console;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;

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
        $this->post('/admin/login', ['email' => 'admin@example.com', 'password' => 'correct horse battery'])->assertRedirect('/admin');

        $this->get('/admin/schools')->assertOk()->assertSee('Test School');
        $this->post('/admin/schools', ['uid' => 'bad', 'name' => 'X'])->assertSessionHasErrors('uid');
        $this->post('/admin/schools', ['uid' => '01abcdefghjkmnpqrstvwxyz09', 'name' => 'Gulf Coast'])->assertRedirect();
        $school = School::where('uid', '01abcdefghjkmnpqrstvwxyz09')->sole();

        $this->post("/admin/schools/{$school->id}/keys", ['label' => 'dev'])->assertSessionHas('new_key');
        $this->get("/admin/schools/{$school->id}")->assertOk()->assertSee('dev');

        $dmzId = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'])->json('dmz_student_id');
        $this->actingAs($admin)->get('/admin/people?q=dana')->assertOk()->assertSee($dmzId);
        $this->get("/admin/people/{$dmzId}")->assertOk()->assertSee('Dana Reyes');
        $this->post("/admin/people/{$dmzId}/purge", ['reason' => 'Privacy request', 'confirm' => 'wrong'])->assertSessionHasErrors('confirm');
        $this->post("/admin/people/{$dmzId}/purge", ['reason' => 'Privacy request', 'confirm' => $dmzId])->assertRedirect('/admin/people');
        $this->get('/admin/audit')->assertOk()->assertSee('person_purged')->assertSee('school_key_issued');
    }

    public function test_an_admin_adds_a_console_with_a_scope_and_a_key(): void
    {
        $this->actingAs(User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('correct horse battery')]));
        $this->post('/admin/consoles', ['name' => 'LEXaiNOVA', 'manages_access' => '1'])->assertRedirect();
        $console = Console::where('name', 'LEXaiNOVA')->sole();
        $this->assertTrue($console->manages_access);

        $this->post("/admin/consoles/{$console->id}/scopes", ['school_id' => $this->school->id, 'company_id' => '', 'see_questions' => '1'])->assertSessionHas('status');
        $this->post("/admin/consoles/{$console->id}/keys", ['label' => 'production'])->assertSessionHas('new_key');
        $this->get("/admin/consoles/{$console->id}")->assertOk()->assertSee('Test School')->assertSee('production');
        $this->get('/admin/consoles')->assertOk()->assertSee('LEXaiNOVA');
        $this->get('/admin/satellites')->assertOk()->assertSee('this DMZ is not a Sun');
        $this->get('/admin/audit')->assertOk()->assertSee('console_scope_added')->assertSee('console_key_issued');
    }

    public function test_an_invited_admin_sets_their_own_password_and_can_change_it(): void
    {
        $this->artisan('dmz:admin:invite', ['email' => 'Luis@Example.com', 'name' => 'Luis'])->assertSuccessful();
        $user = User::where('email', 'luis@example.com')->sole();
        $token = Password::broker()->createToken($user); // the printed link carries one like it
        $this->post('/admin/login', ['email' => 'luis@example.com', 'password' => 'anything at all'])->assertSessionHasErrors('email');

        $this->get('/admin/set-password/wrong?email=luis@example.com')->assertOk()->assertSee('expired');
        $this->get("/admin/set-password/{$token}?email=luis@example.com")->assertOk()->assertSee('Choose a password');
        $this->post("/admin/set-password/{$token}", ['email' => 'luis@example.com', 'password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post("/admin/set-password/{$token}", ['email' => 'luis@example.com', 'password' => 'a long chosen phrase', 'password_confirmation' => 'a long chosen phrase'])->assertRedirect('/admin');
        $this->assertAuthenticatedAs($user);
        $this->post('/admin/logout');
        $this->post("/admin/set-password/{$token}", ['email' => 'luis@example.com', 'password' => 'another long phrase', 'password_confirmation' => 'another long phrase'])->assertSessionHasErrors('email');

        $this->post('/admin/login', ['email' => 'luis@example.com', 'password' => 'a long chosen phrase'])->assertRedirect('/admin');
        $this->get('/admin/password')->assertOk()->assertSee('My password');
        $this->post('/admin/password', ['current_password' => 'wrong', 'password' => 'a newer long phrase', 'password_confirmation' => 'a newer long phrase'])->assertSessionHasErrors('current_password');
        $this->post('/admin/password', ['current_password' => 'a long chosen phrase', 'password' => 'a newer long phrase', 'password_confirmation' => 'a newer long phrase'])->assertRedirect('/admin/password');
        $this->assertTrue(Hash::check('a newer long phrase', $user->fresh()->password));
        $this->get('/admin/audit')->assertOk()->assertSee('admin_invited')->assertSee('admin_password_set')->assertSee('admin_password_changed');
    }
}
