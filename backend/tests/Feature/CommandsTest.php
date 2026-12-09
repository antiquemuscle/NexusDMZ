<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\ConsoleScope;
use App\Models\Person;
use App\Models\Satellite;
use App\Models\SchoolKey;
use App\Models\SunKey;

/** The setup commands bind their arguments (snake_case names) and do their job. */
class CommandsTest extends IntakeTestCase
{
    public function test_commands_with_snake_case_arguments_run(): void
    {
        $this->artisan('dmz:key:revoke', ['key_id' => $this->keyId])->assertSuccessful();
        $this->assertNotNull(SchoolKey::where('key_id', $this->keyId)->value('revoked_at'));

        $this->artisan('dmz:company:add', ['company_id' => 'HARBOR', 'name' => 'Harbor'])->assertSuccessful();
        $this->assertTrue(Company::where('company_id', 'HARBOR')->exists());

        $this->artisan('dmz:console:add', ['name' => 'LEXaiNOVA'])->assertSuccessful();
        $this->artisan('dmz:console:scope', ['console' => 'LEXaiNOVA'])->assertSuccessful();
        $this->artisan('dmz:console:scope:remove', ['scope_id' => ConsoleScope::sole()->id])->assertSuccessful();
        $this->assertSame(0, ConsoleScope::count());

        $this->artisan('dmz:sun:key:issue')->assertSuccessful();
        $key = SunKey::sole();
        $this->artisan('dmz:sun:key:revoke', ['key_id' => $key->key_id])->assertSuccessful();
        $this->assertNotNull($key->fresh()->revoked_at);
    }

    public function test_purge_command(): void
    {
        [$key, $secret] = [$this->keyId, $this->secret];
        $dmzId = $this->register(10, 'Dana', 'Reyes', 'dana@example.com', ['7135550101'], [$key, $secret])->json('dmz_student_id');
        $this->artisan('dmz:purge', ['dmz_id' => $dmzId, '--reason' => 'test'])->assertSuccessful();
        $this->assertSame(0, Person::count());
    }
}
