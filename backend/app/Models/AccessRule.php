<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Who-sees-what for one console user (decision 33), applied inside each console's own scopes. */
class AccessRule extends Model
{
    protected $table = 'access_rules';

    protected $guarded = ['id'];

    /**
     * Console tasks (user, 2026-12-10): a rule naming a level follows the
     * level's console tasks; a rule without one keeps its own switches.
     */
    public const FLAGS = ['console.questions' => 'see_questions', 'console.reports' => 'see_reports', 'console.invitations' => 'invitations', 'console.seats' => 'seats', 'console.links' => 'links', 'console.hubs' => 'hubs', 'console.students' => 'students'];

    public function allows(string $task): bool
    {
        if ($this->level !== null) {
            return (bool) Level::byCode($this->level)?->allows($task);
        }

        return (bool) $this->{self::FLAGS[$task]};
    }

    protected function casts(): array
    {
        return ['companies' => 'array', 'see_questions' => 'boolean', 'see_reports' => 'boolean', 'invitations' => 'boolean', 'seats' => 'boolean', 'links' => 'boolean', 'hubs' => 'boolean', 'students' => 'boolean'];
    }
}
