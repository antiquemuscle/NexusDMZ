<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Who-sees-what for one console user (decision 33), applied inside each console's own scopes. */
class AccessRule extends Model
{
    protected $table = 'access_rules';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['companies' => 'array', 'see_questions' => 'boolean', 'see_reports' => 'boolean', 'invitations' => 'boolean', 'seats' => 'boolean', 'links' => 'boolean'];
    }
}
