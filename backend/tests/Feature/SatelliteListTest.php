<?php

namespace Tests\Feature;

use App\Models\Satellite;
use App\Models\User;
use App\Services\BacklogAlerts;
use Carbon\CarbonInterface;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/** The satellite list and page once a heartbeat has been recorded (crash fixed 2026-12-11). */
class SatelliteListTest extends TestCase
{
    use RefreshDatabase;

    private function satellite(): Satellite
    {
        $s = Satellite::create(['name' => 'testdmz', 'url' => 'https://testdmz.example.test', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48)),
            'last_ok_at' => now()->subMinute()]);
        // Written the way the heartbeat writes it, then read back fresh from the database.
        DB::table('satellites')->where('id', $s->id)->update(['heartbeat_at' => now()->subSeconds(15), 'heartbeat_tried_at' => now()->subSeconds(15)]);

        return $s->fresh();
    }

    public function test_the_list_command_shows_a_satellite_with_a_heartbeat(): void
    {
        $s = $this->satellite();
        $this->assertInstanceOf(CarbonInterface::class, $s->heartbeat_at);
        $this->artisan('dmz:satellite:list')->expectsOutputToContain('testdmz')->assertExitCode(0);
    }

    public function test_the_admin_page_shows_a_satellite_with_a_heartbeat(): void
    {
        $this->satellite();
        $admin = User::create(['name' => 'Admin', 'email' => 'admin@example.com', 'password' => Hash::make('correct horse battery')]);
        $this->actingAs($admin)->get('/admin/satellites')->assertOk()->assertSee('testdmz');
    }

    public function test_an_unreachable_satellite_alert_has_a_time_since(): void
    {
        $s = $this->satellite();
        DB::table('satellites')->where('id', $s->id)->update(['missed_beats' => 1000]);
        $found = app(BacklogAlerts::class)->conditions();
        $this->assertInstanceOf(CarbonInterface::class, $found["satellite:{$s->id}"]['since']);
    }
}
