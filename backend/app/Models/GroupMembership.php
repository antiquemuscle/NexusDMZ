<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class GroupMembership extends Model
{
    protected $table = 'group_memberships';

    protected $guarded = ['id'];
}
