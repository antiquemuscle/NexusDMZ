<?php

namespace Tests\Feature;

use App\Models\School;
use App\Services\Keys;
use App\Support\Signature;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Testing\TestResponse;
use Tests\TestCase;

/** A connected school with a key, and signed requests as NexusLMS sends them. */
abstract class IntakeTestCase extends TestCase
{
    use RefreshDatabase;

    protected School $school;

    protected string $keyId;

    protected string $secret;

    protected function setUp(): void
    {
        parent::setUp();
        [$this->school, $this->keyId, $this->secret] = $this->connectSchool('01abcdefghjkmnpqrstvwxyz01', 'Test School');
    }

    /** @return array{0: School, 1: string, 2: string} */
    protected function connectSchool(string $uid, string $name): array
    {
        $school = School::create(['uid' => $uid, 'name' => $name]);
        $issued = app(Keys::class)->issue($school);

        return [$school, $issued['key']->key_id, $issued['secret']];
    }

    protected function signed(string $method, string $path, array $body = [], ?string $keyId = null, ?string $secret = null, array $headers = []): TestResponse
    {
        $json = $method === 'GET' ? '' : json_encode($body);
        $signed = Signature::headers($keyId ?? $this->keyId, $secret ?? $this->secret, $method, (string) parse_url($path, PHP_URL_PATH), $json);

        return $this->call($method, $path, [], [], [], $this->serverHeaders($headers + $signed + ['Content-Type' => 'application/json', 'Accept' => 'application/json']), $json);
    }

    private function serverHeaders(array $headers): array
    {
        $server = [];
        foreach ($headers as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }
        $server['CONTENT_TYPE'] = $headers['Content-Type'] ?? 'application/json';

        return $server;
    }

    protected function register(int $lmsUserId, string $first, string $last, ?string $email, array $phones = [], ?array $key = null): TestResponse
    {
        return $this->signed('POST', '/v1/students/register', [
            'format_version' => '1', 'lms_user_id' => $lmsUserId, 'first_name' => $first, 'last_name' => $last, 'email' => $email, 'phones' => $phones,
        ], $key[0] ?? null, $key[1] ?? null);
    }
}
