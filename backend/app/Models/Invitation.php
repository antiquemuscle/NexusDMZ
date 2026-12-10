<?php

namespace App\Models;

use App\Services\Seats;
use App\Support\Seq;
use Illuminate\Database\Eloquent\Model;

/**
 * An invitation written by a LEXaiNOVA console, waiting for the student's
 * onboarding (round 5, decisions 97-103). Its ID is the EAN.
 */
class Invitation extends Model
{
    /** Still usable by onboarding. */
    public const OPEN = ['waiting', 'opened'];

    public const FINISHED = ['enrolled', 'partial', 'refused', 'revoked'];

    /** Failed onboarding checks before the invitation locks. */
    public const MAX_CHECKS = 5;

    protected $guarded = ['id'];

    /** Microseconds kept: the newest state wins between DMZs. */
    protected $dateFormat = 'Y-m-d H:i:s.u';

    /**
     * A change marked for the Sun, made where there is no Sun to hand it to
     * (on the Sun itself, or a DMZ standing alone), is ready to push down
     * at once: found in the round 6 live test, an invitation written on the
     * Sun never reached its satellites.
     */
    protected static function booted(): void
    {
        static::saving(function (Invitation $i) {
            if ($i->pending_handup && Seats::isSun()) {
                $i->pending_handup = false;
                $i->seq = Seq::next();
            }
        });
    }

    protected function casts(): array
    {
        return [
            'lines' => 'array', 'school_uids' => 'array', 'values' => 'array', 'parts' => 'array',
            'expires_at' => 'datetime', 'opened_at' => 'datetime', 'locked_at' => 'datetime',
            'revoked_at' => 'datetime', 'state_at' => 'datetime', 'pending_handup' => 'boolean',
        ];
    }

    /** The status as of now: an open invitation past its time is expired; one with too many failed checks is locked. */
    public function currentStatus(): string
    {
        if (in_array($this->status, self::OPEN, true)) {
            if ($this->expires_at && $this->expires_at->isPast()) {
                return 'expired';
            }
            if ($this->locked_at) {
                return 'locked';
            }
        }

        return $this->status;
    }

    public function usable(): bool
    {
        return in_array($this->currentStatus(), self::OPEN, true);
    }
}
