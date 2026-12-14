<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A certificate NexusLMS issued for an enrollment (user, 2026-12-14): number and dates; visible wherever its enrollment is. */
class Certificate extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'expires_at' => 'datetime', 'cancelled_at' => 'datetime', 'changed_at' => 'datetime'];
    }
}
