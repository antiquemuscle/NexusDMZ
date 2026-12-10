<?php

namespace Tests\Feature;

use App\Mail\BacklogAlertMail;
use App\Models\Alert;
use App\Models\AuditEntry;
use App\Models\EnrollmentRequest;
use App\Models\Platform;
use App\Models\Satellite;
use App\Models\SunKey;
use App\Models\User;
use App\Services\BacklogAlerts;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Mail;

/** Backlog alerts (user, 2026-12-09): day 3, day 7 critical, daily reminders until answered, archived when cleared. */
class BacklogAlertsTest extends IntakeTestCase
{
    private User $manager;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $this->manager = User::create(['name' => 'Manager', 'email' => 'manager@example.test', 'password' => bcrypt('a long test password'), 'role' => 'manager']);
        User::create(['name' => 'Auditor', 'email' => 'auditor@example.test', 'password' => bcrypt('a long test password'), 'role' => 'auditor']);
    }

    private function unreachableSatellite(): Satellite
    {
        $this->register(501, 'Test', 'Student', 'test.student@example.test'); // one record waiting for it

        return Satellite::create(['name' => 'testdmz', 'url' => 'https://testdmz.example.test', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48)),
            'last_ok_at' => now()->subDays(1), 'last_error' => 'Connection refused']);
    }

    private function check(): array
    {
        return app(BacklogAlerts::class)->check();
    }

    public function test_an_unreachable_satellite_alerts_at_day_3_reminds_daily_and_goes_critical_at_day_7(): void
    {
        $sat = $this->unreachableSatellite();
        $this->check();
        $alert = Alert::firstOrFail();
        $this->assertNull($alert->level, 'under 3 days: watched, not sent');
        Mail::assertNothingSent();

        $this->travel(2)->days();
        $this->check();
        $this->assertSame('warning', $alert->fresh()->level);
        Mail::assertSent(BacklogAlertMail::class, fn ($m) => $m->hasTo('manager@example.test') && $m->type === 'alert');
        Mail::assertNotSent(BacklogAlertMail::class, fn ($m) => $m->hasTo('auditor@example.test'));

        $this->travel(2)->hours();
        $this->check();
        $this->assertSame(1, $alert->messages()->count(), 'no reminder within the day');
        $this->travel(1)->days();
        $this->check();
        $this->assertSame(['alert', 'reminder'], $alert->messages()->pluck('type')->all());

        // An answer stops reminders; day 7 raises a critical alert that needs its own answer.
        app(BacklogAlerts::class)->answer($alert->fresh(), $this->manager, 'The satellite host is being rebuilt.');
        $this->travel(1)->days();
        $this->check();
        $this->assertSame(['alert', 'reminder', 'answer'], $alert->messages()->pluck('type')->all());
        $this->travel(3)->days();
        $this->check();
        $alert->refresh();
        $this->assertSame('critical', $alert->level);
        $this->assertTrue($alert->needsAnswer());
        Mail::assertSent(BacklogAlertMail::class, fn ($m) => $m->type === 'critical');

        // Back: reminders stop, the event is archived and in the audit log.
        $sat->update(['last_ok_at' => now(), 'last_error' => null]);
        $this->check();
        $this->assertSame('archived', $alert->fresh()->status);
        $this->assertSame('cleared', $alert->messages()->get()->last()->type);
        $this->assertSame(['alert_raised', 'alert_answered', 'alert_critical', 'alert_archived'],
            AuditEntry::where('subject', "alert {$alert->uid}")->orderBy('id')->pluck('action')->all());
    }

    public function test_offline_without_a_backlog_is_no_event(): void
    {
        Satellite::create(['name' => 'idle', 'url' => 'https://idle.example.test', 'key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48)), 'last_ok_at' => now()->subDays(10),
            'feed_cursor' => 1_000_000, 'question_cursor' => 1_000_000]);
        $this->assertSame(0, $this->check()['watching']);
    }

    public function test_a_satellite_notices_the_sun_has_gone_silent_while_enrollments_wait(): void
    {
        SunKey::create(['key_id' => 'sun_k', 'secret' => Crypt::encryptString(str_repeat('s', 48)), 'last_used_at' => now()->subDays(4)]);
        $platform = Platform::create(['name' => 'AeA onboarding', 'school_uids' => [$this->school->uid]]);
        EnrollmentRequest::create(['receipt' => 'enr_test', 'platform_id' => $platform->id, 'idempotency_key' => 'k', 'body_hash' => 'h', 'order_id' => 'TEST-1', 'status' => 'received', 'lines' => [], 'results' => []]);
        $this->check();
        $alert = Alert::where('kind', 'sun_silent')->firstOrFail();
        $this->assertSame('warning', $alert->level);
        $this->assertSame(['enrollment requests' => 1], $alert->backlog);

        // Satellites pass their messages to the Sun; only the Sun reports (user, 2026-12-10).
        Mail::assertNothingSent();
        $this->assertSame([], $alert->messages()->sole()->emailed_to);
        $this->assertFalse($alert->needsAnswer(), 'answers are asked for at the Sun');
        $this->travel(2)->days();
        $this->check();
        $this->assertSame(1, $alert->messages()->count(), 'no reminders on a satellite');

        $handup = BacklogAlerts::handup();
        $this->assertCount(1, $handup);
        $this->assertSame('sun_silent', $handup[0]['alert']['kind']);

        // At the Sun (the same database playing the Sun): kept once, marked with the satellite, not emailed again.
        SunKey::query()->delete();
        $satellite = Satellite::create(['name' => 'testdmz', 'url' => 'https://testdmz.example.test', 'key_id' => 'sun_k2', 'secret' => Crypt::encryptString(str_repeat('t', 48))]);
        $handup[0]['uid'] = 'alm_from_satellite_1'; // here the satellite's own row exists under its uid
        app(BacklogAlerts::class)->fromSatellite($satellite, $handup);
        app(BacklogAlerts::class)->fromSatellite($satellite, $handup);
        $copy = Alert::where('origin', 'testdmz')->sole();
        $this->assertSame(['sun_silent', 'testdmz: The Sun DMZ', 1], [$copy->kind, $copy->subject_name, $copy->messages()->count()]);
        $this->assertStringStartsWith('testdmz (', $copy->messages()->sole()->by);
        $this->assertFalse($copy->needsAnswer(), 'a record of what the satellite saw');
        Mail::assertNothingSent();
        $this->check();
        $this->assertSame('open', $copy->fresh()->status, 'the Sun does not archive what the satellite reported');
    }

    public function test_the_mailbox_shows_alerts_and_needs_a_written_answer(): void
    {
        $this->unreachableSatellite();
        $this->travel(4)->days();
        $this->check();
        $alert = Alert::firstOrFail();
        $this->actingAs($this->manager);
        $this->get('/admin/alerts')->assertOk()->assertSee('Needs an answer')->assertSee('testdmz');
        $this->get("/admin/alerts/{$alert->uid}")->assertOk()->assertSee('Connection refused');
        $this->post("/admin/alerts/{$alert->uid}", ['answer' => ''])->assertSessionHasErrors('answer');
        $this->post("/admin/alerts/{$alert->uid}", ['answer' => 'Looking into it.'])->assertRedirect();
        $this->assertFalse($alert->fresh()->needsAnswer());
    }
}
