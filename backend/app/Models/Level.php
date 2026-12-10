<?php

namespace App\Models;

use App\Support\Seq;
use Illuminate\Database\Eloquent\Model;

/**
 * An admin level (user, 2026-12-10; decision 48): one of the Sun's seven
 * tiers, aligned with the LEXaiNOVA consoles' DaVinci roles. A level is a
 * list of tasks: which of the DMZ's admin pages its admins use, and what a
 * console user at that level may do. Set on the Sun, pushed to satellites.
 */
class Level extends Model
{
    protected $guarded = ['id'];

    public const DOMAINS = ['CLIENT' => 'Client', 'AUX_INSTRUCTOR' => 'Auxiliary instructor', 'EXEC_OPS' => 'Executive / operations'];

    /** Every task a level can hold. Sun tasks gate the DMZ's admin pages; console tasks gate the console API. */
    public const TASKS = [
        'sun.overview' => ['DMZ admin', 'Overview and oversight'],
        'sun.reports' => ['DMZ admin', 'Reports and exports'],
        'sun.schools' => ['DMZ admin', 'Schools and school keys'],
        'sun.consoles' => ['DMZ admin', 'Consoles, console keys and scopes'],
        'sun.satellites' => ['DMZ admin', 'Sun and satellites, heartbeat'],
        'sun.enrollments' => ['DMZ admin', 'Enrollments, invitations and groups, reports to review'],
        'sun.alerts' => ['DMZ admin', 'Alerts (read and answer)'],
        'sun.students' => ['DMZ admin', 'Students (look up)'],
        'sun.purge' => ['DMZ admin', 'Students (purge)'],
        'sun.audit' => ['DMZ admin', 'Audit log'],
        'sun.levels' => ['DMZ admin', 'Levels and admins (Sun only)'],
        'console.questions' => ['Console', 'See question statistics'],
        'console.reports' => ['Console', 'Review reports'],
        'console.invitations' => ['Console', 'Write invitations'],
        'console.seats' => ['Console', 'Issue and revoke seats'],
        'console.links' => ['Console', 'Link companies'],
    ];

    protected function casts(): array
    {
        return ['tasks' => 'array', 'read_only' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(fn (Level $l) => $l->seq = Seq::next()); // pushed to satellites with the next push
    }

    public function allows(string $task): bool
    {
        return in_array($task, $this->tasks ?? [], true);
    }

    public static function byCode(?string $code): ?self
    {
        return $code === null ? null : static::where('code', $code)->first();
    }

    /** A level as it travels to a satellite and to consoles. */
    public static function state(Level $l): array
    {
        return ['code' => $l->code, 'name' => $l->name, 'persona' => $l->persona, 'domain' => $l->domain, 'rank' => $l->rank,
            'scope' => $l->scope, 'read_only' => $l->read_only, 'tasks' => array_values($l->tasks ?? [])];
    }

    /** At a satellite: the Sun's level, as it is. */
    public static function fromSun(array $data): void
    {
        $level = static::firstOrNew(['code' => (string) $data['code']]);
        $level->fill(collect($data)->only(['name', 'persona', 'domain', 'rank', 'scope', 'read_only', 'tasks'])->all())->save();
    }
}
