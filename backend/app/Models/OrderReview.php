<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** An order line waiting for Command Center (user, 2026-12-19; nexusdmz docs/api/console.md 13). */
class OrderReview extends Model
{
    public const OPEN = 'open';

    public const CLOSED = ['resubmitted', 'superseded', 'rejected'];

    protected $guarded = ['id'];

    protected $hidden = ['sensitive'];

    protected function casts(): array
    {
        return [
            'problems' => 'array', 'line' => 'array', 'adjusted' => 'array', 'sensitive_keys' => 'array',
            'resolved_at' => 'datetime',
        ];
    }

    public function request()
    {
        return $this->belongsTo(EnrollmentRequest::class, 'enrollment_request_id');
    }

    public function platform()
    {
        return $this->belongsTo(Platform::class);
    }

    public function school()
    {
        return $this->belongsTo(School::class);
    }

    /** @return array<string, mixed> */
    public function sensitiveValues(): array
    {
        return $this->sensitive ? (array) json_decode(Crypt::decryptString($this->sensitive), true) : [];
    }

    public function isOpen(): bool
    {
        return $this->status === self::OPEN;
    }
}
