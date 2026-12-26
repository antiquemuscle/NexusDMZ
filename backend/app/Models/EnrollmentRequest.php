<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;

/** On a satellite: an enrollment a platform sent, with its receipt (round 3 stages 2, 3, 5). */
class EnrollmentRequest extends Model
{
    public const FINISHED = ['completed', 'partial', 'refused'];

    protected $guarded = ['id'];

    protected $hidden = ['sensitive', 'released'];

    protected function casts(): array
    {
        return [
            'purchaser' => 'array', 'lines' => 'array', 'results' => 'array',
            'collected_at' => 'datetime', 'at_school_at' => 'datetime', 'completed_at' => 'datetime',
            'released_at' => 'datetime', 'released_end_at' => 'datetime',
        ];
    }

    /** Round 6: seats issued or revoked from a console travel as a request without a platform. */
    public function console()
    {
        return $this->belongsTo(Console::class);
    }

    public function platform()
    {
        return $this->belongsTo(Platform::class);
    }

    /** @return array<int|string, array<string, mixed>> index => sensitive values */
    public function sensitiveValues(): array
    {
        return $this->sensitive ? (array) json_decode(Crypt::decryptString($this->sensitive), true) : [];
    }

    /** Certificate fields NexusLMS released (2026-12-26), by line index; [] once read or expired. */
    public function releasedValues(): array
    {
        return $this->released ? (array) json_decode(Crypt::decryptString($this->released), true) : [];
    }

    public function finished(): bool
    {
        return in_array($this->status, self::FINISHED, true);
    }
}
