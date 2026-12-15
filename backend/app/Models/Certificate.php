<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A certificate NexusLMS issued for an enrollment (user, 2026-12-14): number and dates; visible wherever its enrollment is.
 * NexusLMS intent/37 (2026-12-15): its details and its redacted copy (file_path), never the official one.
 */
class Certificate extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['issued_at' => 'datetime', 'expires_at' => 'datetime', 'cancelled_at' => 'datetime', 'changed_at' => 'datetime',
            'completed_on' => 'date', 'instructor' => 'array', 'fields_redacted' => 'array', 'file_received_at' => 'datetime'];
    }
}
