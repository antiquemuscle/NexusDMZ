<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class PersonContact extends Model
{
    protected $table = 'person_contacts';

    protected $guarded = ['id'];
}
