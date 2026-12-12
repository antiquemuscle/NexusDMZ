<?php

namespace Tests\Feature;

use App\Models\AccessRule;
use App\Models\AuditEntry;
use App\Models\CompanyCode;
use App\Models\Console;
use App\Models\ConsoleScope;
use App\Models\Enrollment;
use App\Models\SunKey;
use App\Models\User;
use App\Services\Keys;
use App\Support\Signature;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Hash;
use Illuminate\Testing\TestResponse;

/**
 * Round 8 (intent/32 decisions 115-120, user 2026-12-11): the first 3
 * letters of an EAN are the company code, kept on every enrollment; the
 * Sun maps codes to company IDs (more than one code to a company), from
 * its admin page or an allowed console; a mapped code lets the company
 * see the enrollments carrying it, those from before the mapping too.
 */
class Round8Test extends IntakeTestCase
{
    private array $lexainova;

    private array $client;

    protected function setUp(): void
    {
        parent::setUp();
        $console = Console::create(['name' => 'LEXaiNOVA', 'links' => true]);
        ConsoleScope::create(['console_id' => $console->id, 'school_id' => $this->school->id]);
        $issued = app(Keys::class)->issueConsole($console);
        $this->lexainova = [$issued['key']->key_id, $issued['secret']];
        AccessRule::create(['user' => 'links@example.test', 'companies' => null, 'see_questions' => false, 'links' => true]);
        AccessRule::create(['user' => 'viewer@example.test', 'companies' => null, 'see_questions' => false]);

        $client = Console::create(['name' => 'Client console']);
        ConsoleScope::create(['console_id' => $client->id, 'school_id' => $this->school->id, 'company_id' => 'LONESTAR']);
        $issued = app(Keys::class)->issueConsole($client);
        $this->client = [$issued['key']->key_id, $issued['secret']];
    }

    private function asConsole(string $method, string $uri, array $body = [], ?array $key = null): TestResponse
    {
        $key ??= $this->lexainova;
        $json = $method === 'GET' ? '' : json_encode($body);
        $server = ['CONTENT_TYPE' => 'application/json', 'HTTP_ACCEPT' => 'application/json'];
        foreach (Signature::headers($key[0], $key[1], $method, $uri, $json) as $k => $v) {
            $server['HTTP_'.strtoupper(str_replace('-', '_', $k))] = $v;
        }

        return $this->call($method, $uri, [], [], [], $server, $json);
    }

    /** An enrollment from NexusLMS with this EAN and no company (as an onboarding order makes it). */
    private function enrollment(int $lmsUser, int $lmsEnrollment, ?string $ean): string
    {
        $dmzId = $this->register($lmsUser, 'Test', 'Student'.$lmsUser, "student{$lmsUser}@example.test")->assertOk()->json('dmz_student_id');
        $this->signed('POST', '/v1/events', ['format_version' => '1', 'events' => [['id' => "e{$lmsEnrollment}", 'type' => 'enrollment.created', 'occurred_at' => now()->toIso8601String(), 'payload' => [
            'dmz_student_id' => $dmzId, 'lms_user_id' => $lmsUser, 'lms_enrollment_id' => $lmsEnrollment, 'lms_course_id' => 2, 'company_id' => null, 'ean' => $ean, 'status' => 'active']]]])->assertOk();

        return $dmzId;
    }

    public function test_an_enrollment_keeps_its_eans_company_code(): void
    {
        $this->enrollment(41, 901, 'lns-20261211-UN8Q');
        $this->enrollment(42, 902, '12A-0001');
        $this->enrollment(43, 903, null);
        $this->assertSame(['LNS', null, null], Enrollment::orderBy('lms_enrollment_id')->pluck('company_code')->all());
    }

    public function test_a_mapped_code_shows_its_enrollments_to_the_company_including_earlier_ones(): void
    {
        $this->enrollment(41, 901, 'LNS-20261211-UN8Q');
        $this->enrollment(42, 902, 'OTH-20261211-0001');
        $this->assertCount(0, $this->asConsole('GET', '/v1/console/enrollments', [], $this->client)->json('data'));
        $this->assertCount(0, $this->asConsole('GET', '/v1/console/students', [], $this->client)->json('data'));

        // Mapped after the enrollment arrived: the company sees it, with the code and the company it stands for.
        $this->asConsole('POST', '/v1/console/company-codes?as=links@example.test', ['format_version' => '1', 'code' => 'lns', 'company_id' => 'LONESTAR', 'note' => 'Project Lone Star'])
            ->assertCreated()->assertJsonPath('data.code', 'LNS')->assertJsonPath('data.enrollments', 1);
        $seen = $this->asConsole('GET', '/v1/console/enrollments', [], $this->client)->json('data');
        $this->assertSame(['LNS-20261211-UN8Q'], array_column($seen, 'ean'));
        $this->assertSame('LNS', $seen[0]['company_code']);
        $this->assertSame('LONESTAR', $seen[0]['mapped_company_id']);
        $this->assertCount(1, $this->asConsole('GET', '/v1/console/students', [], $this->client)->json('data'));

        // A second code for the same company.
        $this->asConsole('POST', '/v1/console/company-codes?as=links@example.test', ['format_version' => '1', 'code' => 'OTH', 'company_id' => 'LONESTAR'])->assertCreated();
        $this->assertCount(2, $this->asConsole('GET', '/v1/console/enrollments', [], $this->client)->json('data'));

        // Search by code or by company.
        $this->assertSame(['OTH-20261211-0001'], array_column($this->asConsole('GET', '/v1/console/enrollments?company_code=oth')->json('data'), 'ean'));
        $this->assertCount(2, $this->asConsole('GET', '/v1/console/enrollments?company=LONESTAR')->json('data'));

        // Removing a mapping takes it away again, with the reason audited.
        $this->asConsole('POST', '/v1/console/company-codes/OTH/remove?as=links@example.test', ['reason' => 'Mapped by mistake'])->assertOk();
        $this->assertCount(1, $this->asConsole('GET', '/v1/console/enrollments', [], $this->client)->json('data'));
        $this->assertSame(['company_code_set', 'company_code_set', 'company_code_removed'], AuditEntry::where('action', 'like', 'company_code_%')->orderBy('id')->pluck('action')->all());
    }

    public function test_only_an_allowed_console_user_maps_codes_and_codes_are_letters(): void
    {
        $body = ['format_version' => '1', 'code' => 'LNS', 'company_id' => 'LONESTAR'];
        $this->asConsole('POST', '/v1/console/company-codes', $body)->assertStatus(403)->assertJsonPath('error', 'as_required');
        $this->asConsole('POST', '/v1/console/company-codes?as=viewer@example.test', $body)->assertStatus(403)->assertJsonPath('error', 'links_not_allowed');
        $this->asConsole('POST', '/v1/console/company-codes?as=links@example.test', ['code' => 'L1S'] + $body)->assertStatus(422);
        $this->asConsole('POST', '/v1/console/company-codes?as=links@example.test', ['company_id' => 'RETAIL'] + $body)->assertStatus(422);
        $this->asConsole('POST', '/v1/console/company-codes?as=links@example.test', $body)->assertCreated();
        $this->asConsole('POST', '/v1/console/company-codes?as=links@example.test', $body)->assertOk(); // unchanged
        $this->assertSame(1, CompanyCode::count());
        // A console limited to its company sees only that company's codes.
        $this->assertSame(['LNS'], array_column($this->asConsole('GET', '/v1/console/company-codes', [], $this->client)->json('data'), 'code'));
    }

    public function test_codes_are_kept_at_the_sun_only(): void
    {
        SunKey::create(['key_id' => 'sunk_test', 'secret' => Crypt::encryptString(str_repeat('k', 48))]);
        $this->asConsole('POST', '/v1/console/company-codes?as=links@example.test', ['format_version' => '1', 'code' => 'LNS', 'company_id' => 'LONESTAR'])
            ->assertStatus(409)->assertJsonPath('error', 'sun_only');
    }

    public function test_the_admin_page_maps_codes_and_finds_enrollments(): void
    {
        $dmzId = $this->enrollment(41, 901, 'LNS-20261211-UN8Q');
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('correct horse battery')]);
        $this->actingAs($admin)->get('/admin/companies')->assertOk()->assertSee('Codes seen with no company yet')->assertSee('LNS');
        $this->post('/admin/companies', ['code' => 'lns', 'company_id' => 'LONESTAR'])->assertRedirect();
        $this->assertSame('LONESTAR', CompanyCode::where('code', 'LNS')->value('company_id'));
        $this->get('/admin/companies?q=LONESTAR')->assertOk()->assertSee('LNS-20261211-UN8Q')->assertSee($dmzId);
        $this->post('/admin/companies/LNS/remove', ['reason' => 'Test'])->assertRedirect();
        $this->assertSame(0, CompanyCode::count());
    }
}
