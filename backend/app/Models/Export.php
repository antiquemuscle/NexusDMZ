<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** One report export: who, which report, the filters, how many rows, and a fingerprint of the file. */
class Export extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['filters' => 'array'];
    }
}
