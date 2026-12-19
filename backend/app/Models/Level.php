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

    /**
     * The DMZ's admin areas (user, 2026-12-10: the DMZ admin decides from a
     * dashboard what each level can see and change). Each area is None, See
     * or Change; "see" is the task itself, "change" is the task + ".change".
     * Areas that hold only reads have no Change.
     */
    public const AREAS = [
        'sun.overview' => ['Overview and oversight', false],
        'sun.reports' => ['Reports and exports', false],
        'sun.enrollments' => ['Enrollments, invitations and groups, reports to review', false],
        'sun.order_reviews' => ['Order reviews (Change = correct and resubmit, or reject, a held order line)', true],
        'sun.companies' => ['Company codes (Change = map a code to a company)', true],
        'sun.hubs' => ['Range hubs by company code (Change = keep any list, and RETAIL)', true],
        'sun.schools' => ['Schools and school keys', true],
        'sun.consoles' => ['Consoles, console keys and scopes', true],
        'sun.satellites' => ['Sun and satellites (heartbeat)', true],
        'sun.alerts' => ['Alerts (Change = answer them)', true],
        'sun.students' => ['Students (Change = purge)', true],
        'sun.audit' => ['Audit log', false],
        'sun.levels' => ['Levels and admins (this dashboard)', true],
        'field.instructors' => ['Instructor DMZ: field instructors', true],
        'field.enrollments' => ['Instructor DMZ: practical enrollments received from the Sun', false],
        'field.clients' => ['Instructor DMZ: client keys for field apps', true],
        'field.dispatch' => ['Instructor DMZ: locations and dispatch (proposed classes)', true],
    ];

    /** What a console user at the level may do through the console API. */
    public const CONSOLE = [
        'console.questions' => 'See question statistics',
        'console.reports' => 'Review reports',
        'console.invitations' => 'Write invitations',
        'console.seats' => 'Issue and revoke seats',
        'console.links' => 'Link companies',
        'console.hubs' => 'Keep range hubs',
        'console.students' => 'Revoke enrollments, switch students off and on',
    ];

    /** Every task a level can hold. */
    public static function allTasks(): array
    {
        $tasks = [];
        foreach (self::AREAS as $area => [, $changes]) {
            $tasks[] = $area;
            if ($changes) {
                $tasks[] = "{$area}.change";
            }
        }

        return array_merge($tasks, array_keys(self::CONSOLE));
    }

    /** none | see | change for one area. */
    public function mode(string $area): string
    {
        return $this->allows("{$area}.change") ? 'change' : ($this->allows($area) ? 'see' : 'none');
    }

    protected function casts(): array
    {
        return ['tasks' => 'array', 'read_only' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(function (Level $l) {
            $l->seq = Seq::next(); // pushed to satellites with the next push
            // Read-only: the level changes nothing on the DMZ (it follows from the areas).
            $l->read_only = ! collect($l->tasks ?? [])->contains(fn ($t) => str_ends_with($t, '.change'));
        });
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
