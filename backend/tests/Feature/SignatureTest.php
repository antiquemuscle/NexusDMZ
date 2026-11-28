<?php

namespace Tests\Feature;

use App\Models\SchoolKey;
use App\Services\Keys;
use App\Support\Signature;

class SignatureTest extends IntakeTestCase
{
    public function test_a_signed_request_is_accepted_and_names_the_school(): void
    {
        $this->signed('GET', '/v1/ping')->assertOk()->assertJsonPath('school', $this->school->uid);
        $this->assertNotNull(SchoolKey::where('key_id', $this->keyId)->value('last_used_at'));
    }

    public function test_unsigned_wrong_or_stale_requests_are_refused(): void
    {
        $this->getJson('/v1/ping')->assertUnauthorized()->assertJsonPath('error', 'unsigned');
        $this->signed('GET', '/v1/ping', secret: 'not-the-secret')->assertUnauthorized()->assertJsonPath('error', 'bad_signature');
        $this->signed('GET', '/v1/ping', keyId: 'sk_nobody')->assertUnauthorized()->assertJsonPath('error', 'unknown_key');

        $old = (string) (time() - Signature::WINDOW_SECONDS - 10);
        $this->call('GET', '/v1/ping', [], [], [], [
            'HTTP_X_NEXUSDMZ_KEY' => $this->keyId, 'HTTP_X_NEXUSDMZ_TIMESTAMP' => $old, 'HTTP_X_NEXUSDMZ_NONCE' => str_repeat('a', 32),
            'HTTP_X_NEXUSDMZ_SIGNATURE' => Signature::make($this->secret, $old, str_repeat('a', 32), 'GET', '/v1/ping', ''), 'HTTP_ACCEPT' => 'application/json',
        ])->assertUnauthorized()->assertJsonPath('error', 'stale_timestamp');
    }

    public function test_a_body_changed_after_signing_is_refused(): void
    {
        $headers = Signature::headers($this->keyId, $this->secret, 'POST', '/v1/events', '{"a":1}');
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->call('POST', '/v1/events', [], [], [], $server, '{"a":2}')->assertUnauthorized()->assertJsonPath('error', 'bad_signature');
    }

    public function test_a_replayed_request_is_refused(): void
    {
        $headers = Signature::headers($this->keyId, $this->secret, 'GET', '/v1/ping', '');
        $server = ['HTTP_ACCEPT' => 'application/json'];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $this->call('GET', '/v1/ping', [], [], [], $server)->assertOk();
        $this->call('GET', '/v1/ping', [], [], [], $server)->assertUnauthorized()->assertJsonPath('error', 'replayed');
    }

    public function test_keys_rotate_two_live_at_most_and_revoked_keys_stop_working(): void
    {
        $keys = app(Keys::class);
        $second = $keys->issue($this->school);
        $this->expectExceptionMessage('already has 2 live keys');
        try {
            $keys->issue($this->school);
        } finally {
            $this->signed('GET', '/v1/ping', keyId: $second['key']->key_id, secret: $second['secret'])->assertOk();
            $keys->revoke(SchoolKey::where('key_id', $this->keyId)->sole());
            $this->signed('GET', '/v1/ping')->assertUnauthorized()->assertJsonPath('error', 'unknown_key');
            $this->signed('GET', '/v1/ping', keyId: $second['key']->key_id, secret: $second['secret'])->assertOk();
        }
    }

    public function test_a_suspended_school_is_refused(): void
    {
        $this->school->update(['status' => 'suspended']);
        $this->signed('GET', '/v1/ping')->assertUnauthorized();
    }
}
