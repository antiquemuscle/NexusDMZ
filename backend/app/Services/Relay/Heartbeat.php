<?php

namespace App\Services\Relay;

use App\Models\AuditEntry;
use App\Models\Satellite;
use App\Models\Setting;
use App\Support\Signature;
use Illuminate\Http\Client\Pool;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;

/**
 * The Sun's heartbeat to its satellites (user, 2026-12-10): every 15
 * seconds a signed ping to each active satellite, all at once. Each beat is
 * counted (answered, missed, missed in a row). The thresholds set on the Sun
 * say how many beats in a row may be missed before an alert and before a
 * critical alert (BacklogAlerts); a satellite may have its own.
 */
class Heartbeat
{
    public const SETTING = 'heartbeat_thresholds';

    public const SECONDS = 15;

    public const DEFAULTS = ['warning' => 20, 'critical' => 240]; // 5 minutes, 1 hour

    private const PATH = '/v1/sun/ping';

    /** The Sun's thresholds, in missed beats in a row. @return array{warning: int, critical: int} */
    public static function thresholds(): array
    {
        $t = (array) Setting::get(self::SETTING, []) + self::DEFAULTS;

        return ['warning' => (int) $t['warning'], 'critical' => (int) $t['critical']];
    }

    /** @return array{warning: int, critical: int} */
    public static function thresholdsFor(Satellite $s): array
    {
        $sun = self::thresholds();

        return ['warning' => $s->heartbeat_warning ?? $sun['warning'], 'critical' => $s->heartbeat_critical ?? $sun['critical']];
    }

    public static function setThresholds(int $warning, int $critical, ?Satellite $satellite = null): void
    {
        abort_unless($warning >= 1 && $critical > $warning, 422, 'The critical threshold must be above the alert threshold, and both at least 1.');
        if ($satellite) {
            $satellite->update(['heartbeat_warning' => $warning, 'heartbeat_critical' => $critical]);
        } else {
            Setting::put(self::SETTING, ['warning' => $warning, 'critical' => $critical]);
        }
        AuditEntry::record('heartbeat_thresholds', $satellite ? "satellite {$satellite->name}" : 'the Sun', ['warning' => $warning, 'critical' => $critical]);
    }

    /**
     * One beat to every active satellite. @return array<string, bool> name => answered
     */
    public function beat(): array
    {
        $satellites = Satellite::where('status', 'active')->orderBy('id')->get();
        if ($satellites->isEmpty()) {
            return [];
        }
        $responses = Http::pool(fn (Pool $pool) => $satellites->map(fn (Satellite $s) => $pool->as((string) $s->id)
            ->withHeaders(Signature::headers($s->key_id, $s->secretValue(), 'GET', self::PATH, '') + ['Accept' => 'application/json'])
            ->connectTimeout(5)->timeout(5)->get(rtrim($s->url, '/').self::PATH))->all());

        $out = [];
        foreach ($satellites as $s) {
            $r = $responses[(string) $s->id] ?? null;
            $ok = $r instanceof Response && $r->successful() && $r->json('role') === 'satellite';
            $error = $ok ? null : ($r instanceof \Throwable ? mb_substr($r->getMessage(), 0, 300)
                : ($r instanceof Response ? "HTTP {$r->status()}" : 'no answer'));
            $s->forceFill($ok
                ? ['heartbeat_at' => now(), 'heartbeat_tried_at' => now(), 'missed_beats' => 0, 'beats_ok' => $s->beats_ok + 1, 'last_beat_error' => null]
                : ['heartbeat_tried_at' => now(), 'missed_beats' => $s->missed_beats + 1, 'beats_missed' => $s->beats_missed + 1, 'last_beat_error' => $error])->save();
            $out[$s->name] = $ok;
        }

        return $out;
    }
}
