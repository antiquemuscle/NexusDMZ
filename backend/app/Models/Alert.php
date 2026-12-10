<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A backlog event (an offline hop with something waiting) and its messages. */
class Alert extends Model
{
    protected $guarded = ['id'];

    public const KINDS = [
        'satellite_unreachable' => 'Satellite unreachable',
        'school_not_cycling' => 'School not collecting',
        'sun_silent' => 'Sun silent',
    ];

    protected function casts(): array
    {
        return ['backlog' => 'array', 'offline_since' => 'datetime', 'warned_at' => 'datetime', 'critical_at' => 'datetime',
            'last_sent_at' => 'datetime', 'answered_at' => 'datetime', 'cleared_at' => 'datetime'];
    }

    public function messages()
    {
        return $this->hasMany(AlertMessage::class)->orderBy('id');
    }

    /** Raised (day 3 or later) and not answered at its current level. */
    public function needsAnswer(): bool
    {
        return $this->status === 'open' && $this->level !== null && $this->answered_at === null;
    }

    public function kindLabel(): string
    {
        return self::KINDS[$this->kind] ?? $this->kind;
    }
}
