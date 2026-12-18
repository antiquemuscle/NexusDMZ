<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/** A management console that reads from this DMZ (intent/32), e.g. LEXaiNOVA. */
class Console extends Model
{
    protected $table = 'consoles';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['manages_access' => 'boolean', 'invites' => 'boolean', 'seats' => 'boolean', 'links' => 'boolean', 'hubs' => 'boolean', 'students' => 'boolean', 'last_request_at' => 'datetime'];
    }

    public function keys(): HasMany
    {
        return $this->hasMany(ConsoleKey::class);
    }

    public function scopes(): HasMany
    {
        return $this->hasMany(ConsoleScope::class);
    }
}
