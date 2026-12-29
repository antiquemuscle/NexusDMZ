<?php

namespace Tests\Feature;

use App\Models\AuditEntry;
use App\Models\FieldClientKey;
use App\Models\Instructor;
use App\Models\ProvisioningKey;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

/** User 2026-12-29: accounts from the governance suite's Kiosk dashboard, and the LTC licence. */
class InstructorProvisioningTest extends TestCase
{
    use RefreshDatabase;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        config(['dmz.kind' => 'instructor']);
        $this->token = ProvisioningKey::issue('governance suite')[1];
    }

    private function send(string $ref, array $over = [], ?string $token = null)
    {
        return $this->flushHeaders()->withToken($token ?? $this->token)->putJson("/v1/provision/instructors/{$ref}", $over + [
            'name' => 'Pat Field', 'email' => 'Pat@Example.com', 'type' => 'external', 'psb_licence' => '012345', 'ltc_licence' => '7654321',
        ]);
    }

    public function test_the_suite_creates_an_account_with_both_licences_and_no_setup_link(): void
    {
        $r = $this->send('gov-7')->assertCreated()
            ->assertJsonPath('created', true)->assertJsonPath('instructor.email', 'pat@example.com')
            ->assertJsonPath('instructor.psb_licence', '012345')->assertJsonPath('instructor.ltc_licence', '7654321');
        $this->assertArrayNotHasKey('setup_link', $r->json());
        $i = Instructor::where('external_ref', 'gov-7')->firstOrFail();
        $this->assertSame(['governance', 'external', '7654321'], [$i->source, $i->type, $i->ltc_licence_no]);
        $this->assertNull($i->password);
        $this->assertNull($i->setup_token_hash, 'they never sign in to the DMZ itself');
        $this->assertTrue(AuditEntry::where('action', 'instructor_added')->where('actor', 'provisioning')->exists());
    }

    public function test_sending_again_updates_without_a_new_link_and_keeps_the_password(): void
    {
        $this->send('gov-7')->assertCreated();
        $i = Instructor::where('external_ref', 'gov-7')->first();
        $i->forceFill(['password' => 'chosen by them', 'totp_secret' => 'JBSWY3DPEHPK3PXP', 'totp_confirmed_at' => now()])->save();

        $r = $this->send('gov-7', ['email' => 'pat.new@example.com', 'ltc_licence' => '1112223'])->assertOk()->assertJsonPath('created', false);
        $this->assertArrayNotHasKey('setup_link', $r->json());
        $i->refresh();
        $this->assertSame(['pat.new@example.com', '1112223'], [$i->email, $i->ltc_licence_no]);
        $this->assertTrue($i->hasAuthenticator() == true && $i->password !== null, 'an update never resets their sign-in');
        $this->assertSame(['email', 'ltc_licence_no'], AuditEntry::where('action', 'instructor_updated')->latest('id')->first()->details['fields']);
    }

    public function test_an_account_made_here_first_is_linked_by_email(): void
    {
        $old = Instructor::create(['name' => 'Pat Field', 'email' => 'pat@example.com', 'licence_no' => '012345', 'type' => 'external']);
        $this->send('gov-7')->assertOk()->assertJsonPath('created', false)->assertJsonPath('instructor.id', $old->uid);
        $this->assertSame('gov-7', $old->refresh()->external_ref);
        $this->assertSame(1, Instructor::count());
    }

    public function test_an_email_held_by_someone_else_is_refused(): void
    {
        $this->send('gov-7')->assertCreated();
        $this->send('gov-8')->assertStatus(409); // pat@ is linked to gov-7
        $this->send('gov-9', ['email' => 'other@example.com'])->assertCreated();
        $this->send('gov-9', ['email' => 'pat@example.com'])->assertStatus(409);
    }

    public function test_suspending_from_the_suite_signs_them_out(): void
    {
        $this->send('gov-7')->assertCreated();
        $i = Instructor::where('external_ref', 'gov-7')->first();
        $key = FieldClientKey::issue('web_portal', 'test')[0];
        $i->sessions()->create(['field_client_key_id' => $key->id, 'prefix' => 'fs_x', 'hashed' => str_repeat('a', 64), 'expires_at' => now()->addHour(), 'last_seen_at' => now()]);

        $this->send('gov-7', ['status' => 'suspended'])->assertOk()->assertJsonPath('instructor.status', 'suspended');
        $this->assertSame(0, $i->sessions()->whereNull('ended_at')->count());
        $this->send('gov-7', ['status' => 'active'])->assertOk()->assertJsonPath('instructor.status', 'active');
    }

    public function test_the_list(): void
    {
        $this->send('gov-7')->assertCreated();
        $this->withToken($this->token)->getJson('/v1/provision/instructors')->assertOk()
            ->assertJsonPath('instructors.0.ref', 'gov-7')->assertJsonMissingPath('instructors.0.password');
    }

    public function test_only_a_live_provisioning_key_gets_in(): void
    {
        $this->send('gov-7', [], 'nope')->assertUnauthorized();
        $this->send('gov-7', [], FieldClientKey::issue('aea_kiosk', 'kiosk')[1])->assertUnauthorized(); // a device key is not enough
        ProvisioningKey::query()->update(['revoked_at' => now()]);
        $this->send('gov-7')->assertUnauthorized();
        config(['dmz.kind' => 'cluster']);
        $this->send('gov-7', [], ProvisioningKey::issue()[1])->assertNotFound();
    }

    private function delegated(string $ref, ?string $client = null, ?string $pv = null)
    {
        return $this->flushHeaders()->withToken($client ?? FieldClientKey::issue('web_portal', 'suite')[1])->withHeader('X-Provisioning-Key', $pv ?? $this->token)
            ->postJson('/v1/field/session/delegated', ['instructor_ref' => $ref]);
    }

    public function test_the_kiosk_dashboard_gets_a_field_session_for_an_instructor_it_signed_in(): void
    {
        $this->send('gov-7')->assertCreated();
        $client = FieldClientKey::issue('web_portal', 'suite')[1];
        $r = $this->delegated('gov-7', $client)->assertCreated()
            ->assertJsonPath('instructor.licence_no', '012345')->assertJsonPath('instructor.ltc_licence_no', '7654321');
        // The session works on the field API like any other.
        $this->withToken($client)->withHeader('X-Field-Session', $r->json('session_token'))->getJson('/v1/field/me')->assertOk()->assertJsonPath('instructor.name', 'Pat Field');
        $this->assertTrue(AuditEntry::where('action', 'instructor_signed_in')->where('actor', 'kiosk dashboard')->exists());
        $this->assertNotNull(Instructor::where('external_ref', 'gov-7')->first()->last_signed_in_at);
    }

    public function test_a_delegated_session_needs_both_keys_a_known_active_instructor_and_an_allowed_device(): void
    {
        $this->send('gov-7')->assertCreated();
        $this->delegated('gov-7', null, 'nope')->assertUnauthorized();
        $this->flushHeaders()->withToken(FieldClientKey::issue('web_portal', 'x')[1])->postJson('/v1/field/session/delegated', ['instructor_ref' => 'gov-7'])->assertUnauthorized();
        $this->flushHeaders()->withHeader('X-Provisioning-Key', $this->token)->postJson('/v1/field/session/delegated', ['instructor_ref' => 'gov-7'])->assertUnauthorized(); // no client key
        $this->delegated('gov-99')->assertNotFound();
        $this->delegated('gov-7', FieldClientKey::issue('aea_kiosk', 'laptop')[1])->assertForbidden()->assertJsonPath('error', 'client_not_allowed'); // external on an AeA laptop
        $this->send('gov-7', ['status' => 'suspended'])->assertOk();
        $this->delegated('gov-7')->assertForbidden()->assertJsonPath('error', 'suspended');
    }
}
