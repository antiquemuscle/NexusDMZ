<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A license on a student's NexusLMS dashboard (user, 2026-12-14). Shown to
 * a console only when the student shared it under the sharing agreement and
 * the console's company is one of their employers (ConsoleAccess, as for a
 * shared RETAIL course); a whole-school scope sees them all.
 */
class License extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_on' => 'date', 'is_home' => 'boolean', 'shared' => 'boolean', 'removed_at' => 'datetime', 'changed_at' => 'datetime'];
    }
}
