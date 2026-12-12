<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\FieldClientKey;
use App\Models\FieldSession;
use App\Models\Instructor;
use App\Models\User;
use App\Support\Totp;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** The instructor DMZ, stage 1 (intent/36): accounts, client keys, TOTP sign-in. */
class InstructorDmzAccountsTest extends TestCase
{
    use RefreshDatabase;

    private string $secret = 'JBSWY3DPEHPK3PXPJBSWY3DPEHPK3PXP';

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmz.kind' => 'instructor']);
    }

    private function instructor(string $type = 'internal', string $email = 'sam@example.com'): Instructor
    {
        $i = Instructor::create(['name' => 'Sam Instructor', 'email' => $email, 'licence_no' => 'F0000000', 'type' => $type]);
        $i->forceFill(['password' => 'correct horse battery', 'totp_secret' => $this->secret, 'totp_confirmed_at' => now()])->save();

        return $i;
    }

    private function key(string $kind = 'aea_kiosk'): string
    {
        return FieldClientKey::issue($kind, 'test')[1];
    }

    private function signIn(string $key, array $over = []): TestResponse
    {
        return $this->withToken($key)->postJson('/v1/field/session', $over + ['email' => 'sam@example.com', 'password' => 'correct horse battery', 'totp' => Totp::code($this->secret, Totp::step())]);
    }

    public function test_totp_matches_rfc_6238(): void
    {
        // RFC 6238 appendix B, SHA-1 seed "12345678901234567890" at T=59: 94287082 (8 digits).
        $secret = Totp::base32('12345678901234567890');
        $this->assertSame('94287082', Totp::code($secret, Totp::step(59), 8));
        $this->assertSame('287082', Totp::code($secret, Totp::step(59)));
        $this->assertSame(Totp::step(59), Totp::verify($secret, '287082', null, 59));
        $this->assertNull(Totp::verify($secret, '287082', Totp::step(59), 59), 'a code is never accepted twice');
        $this->assertSame('12345678901234567890', Totp::unbase32($secret));
    }

    public function test_the_field_api_is_only_on_the_instructor_dmz_and_the_cluster_apis_are_not(): void
    {
        $key = $this->key();
        config(['dmz.kind' => 'cluster']);
        $this->signIn($key)->assertNotFound();
        $this->get('/instructor/login')->assertNotFound();
        config(['dmz.kind' => 'instructor']);
        $this->getJson('/v1/ping')->assertNotFound();
        $this->getJson('/v1/console/ping')->assertNotFound();
        $this->getJson('/v1/enroll/ping')->assertNotFound();
    }

    public function test_an_instructor_signs_in_uses_the_session_and_signs_out(): void
    {
        $this->instructor();
        $key = $this->key();
        $res = $this->signIn($key)->assertCreated()
            ->assertJsonPath('instructor.name', 'Sam Instructor')->assertJsonPath('instructor.licence_no', 'F0000000')
            ->assertJsonPath('client.kind', 'aea_kiosk')->assertJsonPath('client.offline_packages', true)->assertJsonPath('idle_minutes', 15);
        $token = $res->json('session_token');
        $this->assertStringStartsWith('fs_', $token);

        $this->withToken($key)->withHeader('X-Field-Session', $token)->getJson('/v1/field/me')->assertOk()->assertJsonPath('instructor.type', 'internal');
        // The session belongs to the client key it was started on.
        $this->withToken($this->key('web_portal'))->withHeader('X-Field-Session', $token)->getJson('/v1/field/me')->assertUnauthorized();
        $this->withToken($key)->withHeader('X-Field-Session', $token)->deleteJson('/v1/field/session')->assertNoContent();
        $this->withToken($key)->withHeader('X-Field-Session', $token)->getJson('/v1/field/me')->assertUnauthorized()->assertJsonPath('error', 'session_expired');
        $this->assertTrue(AuditEntry::where('action', 'instructor_signed_in')->exists());
    }

    public function test_wrong_email_password_or_code_get_the_same_answer_and_five_lock_the_account(): void
    {
        $i = $this->instructor();
        $key = $this->key();
        $this->withToken('fc_nope.nope')->postJson('/v1/field/session', [])->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
        $this->signIn($key, ['email' => 'nobody@example.com'])->assertUnauthorized()->assertJsonPath('error', 'invalid_credentials');
        $this->signIn($key, ['password' => 'wrong'])->assertJsonPath('error', 'invalid_credentials');
        $this->signIn($key, ['totp' => '000000'])->assertJsonPath('error', 'invalid_credentials');
        $this->signIn($key, ['totp' => '000001']);
        $this->signIn($key, ['totp' => '000002']);
        $this->signIn($key, ['totp' => '000003'])->assertStatus(401);
        $this->assertTrue($i->fresh()->isLocked());
        $this->signIn($key)->assertStatus(423)->assertJsonPath('error', 'locked')->assertHeader('Retry-After');
        $this->artisan('dmz:instructor:unlock', ['email' => 'sam@example.com'])->assertSuccessful();
        $this->signIn($key)->assertCreated();
    }

    public function test_a_used_code_is_refused_the_second_time(): void
    {
        $this->instructor();
        $key = $this->key();
        $code = Totp::code($this->secret, Totp::step());
        $this->signIn($key, ['totp' => $code])->assertCreated();
        $this->signIn($key, ['totp' => $code])->assertUnauthorized();
    }

    public function test_external_instructors_cant_use_aea_laptops_or_phones_and_never_store_offline(): void
    {
        $this->instructor('external');
        $this->signIn($this->key('aea_kiosk'))->assertForbidden()->assertJsonPath('error', 'client_not_allowed');
        $this->travel(30)->seconds(); // each code is used once
        $this->signIn($this->key('phone'))->assertForbidden();
        $this->travel(30)->seconds();
        $this->signIn($this->key('web_portal'))->assertCreated()->assertJsonPath('client.offline_packages', false);
    }

    public function test_sessions_end_after_15_idle_minutes_or_12_hours(): void
    {
        $this->instructor();
        $key = $this->key();
        $token = $this->signIn($key)->json('session_token');
        $me = fn () => $this->withToken($key)->withHeader('X-Field-Session', $token)->getJson('/v1/field/me');

        $this->travel(14)->minutes();
        $me()->assertOk();
        $this->travel(16)->minutes();
        $me()->assertUnauthorized();

        $token = $this->signIn($key, ['totp' => Totp::code($this->secret, Totp::step())])->json('session_token');
        for ($m = 0; $m < 12 * 60; $m += 10) {
            $this->travel(10)->minutes();
        }
        $this->assertNull(FieldSession::findLive($token, FieldClientKey::first()));
    }

    public function test_suspending_or_revoking_signs_out(): void
    {
        $i = $this->instructor();
        $key = $this->key();
        $token = $this->signIn($key)->json('session_token');
        $this->artisan('dmz:instructor:status', ['email' => 'sam@example.com', 'status' => 'suspended'])->assertSuccessful();
        $this->withToken($key)->withHeader('X-Field-Session', $token)->getJson('/v1/field/me')->assertUnauthorized();
        $this->travel(1)->minutes();
        $this->signIn($key)->assertForbidden()->assertJsonPath('error', 'account_suspended');

        $i->forceFill(['status' => 'active'])->save();
        $this->travel(1)->minutes();
        $token = $this->signIn($key)->json('session_token');
        $prefix = FieldClientKey::first()->prefix;
        $this->artisan('dmz:field:revoke', ['prefix' => $prefix])->assertSuccessful();
        $this->withToken($key)->withHeader('X-Field-Session', $token)->getJson('/v1/field/me')->assertUnauthorized()->assertJsonPath('error', 'unauthenticated');
    }

    public function test_an_admin_adds_an_instructor_who_sets_up_and_signs_in_on_the_pages(): void
    {
        $admin = User::create(['name' => 'Ops', 'email' => 'ops@example.com', 'password' => Hash::make('x'), 'level' => 'OPS']);
        $this->actingAs($admin)->get('/admin')->assertRedirect('/admin/instructors');
        $this->get('/admin/schools')->assertNotFound();
        $this->post('/admin/instructors', ['name' => 'Pat Field', 'email' => 'Pat@Example.com', 'licence_no' => 'F1111111', 'type' => 'external'])
            ->assertRedirect('/admin/instructors')->assertSessionHas('setup_link');
        $link = session('setup_link')['link'];
        $token = basename(parse_url($link, PHP_URL_PATH));
        $this->get('/admin/instructors')->assertOk()->assertSee('Pat Field')->assertSee('not set up');
        $this->post('/admin/clients', ['kind' => 'web_portal', 'label' => 'Luis portal'])->assertSessionHas('new_key');
        auth()->logout();

        $this->get("/instructor/setup/{$token}")->assertOk()->assertSee('Step 1 of 2');
        $this->post("/instructor/setup/{$token}", ['password' => 'short', 'password_confirmation' => 'short'])->assertSessionHasErrors('password');
        $this->post("/instructor/setup/{$token}", ['password' => 'a long enough password', 'password_confirmation' => 'a long enough password'])
            ->assertRedirect("/instructor/setup/{$token}/authenticator");
        $this->get("/instructor/setup/{$token}/authenticator")->assertOk()->assertSee('<svg', false);
        $pat = Instructor::where('email', 'pat@example.com')->sole();
        $secret = session("instructor_setup.{$pat->id}");
        $this->post("/instructor/setup/{$token}/authenticator", ['code' => '000000'])->assertSessionHasErrors('code');
        $this->post("/instructor/setup/{$token}/authenticator", ['code' => Totp::code($secret, Totp::step())])->assertRedirect('/instructor');
        $this->get('/instructor')->assertOk()->assertSee('Welcome, Pat Field')->assertSee('External');
        $this->get("/instructor/setup/{$token}")->assertSee('expired'); // one use

        $this->post('/instructor/logout')->assertRedirect('/instructor/login');
        $this->get('/instructor')->assertRedirect('/instructor/login');
        $this->travel(1)->minutes();
        $this->post('/instructor/login', ['email' => 'pat@example.com', 'password' => 'a long enough password', 'code' => '000000'])->assertSessionHasErrors('email');
        $this->post('/instructor/login', ['email' => 'pat@example.com', 'password' => 'a long enough password', 'code' => Totp::code($secret, Totp::step())])->assertRedirect('/instructor');
    }

    public function test_the_admin_pages_for_instructors_are_not_on_the_sun(): void
    {
        config(['dmz.kind' => 'cluster']);
        $admin = User::create(['name' => 'Ops', 'email' => 'ops@example.com', 'password' => Hash::make('x'), 'level' => 'EXEC']);
        $this->actingAs($admin)->get('/admin/instructors')->assertNotFound();
        $this->get('/admin/schools')->assertOk();
    }
}
