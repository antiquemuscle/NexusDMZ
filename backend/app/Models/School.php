<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class School extends Model
{
    protected $table = 'schools';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['last_event_at' => 'datetime'];
    }

    public function keys(): HasMany { return $this->hasMany(SchoolKey::class); }

    public function students(): HasMany { return $this->hasMany(SchoolStudent::class); }
}
