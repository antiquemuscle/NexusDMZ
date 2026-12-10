<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * What a console may have (decision 12). Each row: a school (null = every
 * school) and a company (null = every company and every independent
 * student). A company row also covers independent students who gave that
 * company permission (decision 17). see_questions: question content for
 * that school's bank (decision 19).
 */
class ConsoleScope extends Model
{
    protected $table = 'console_scopes';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['see_questions' => 'boolean'];
    }

    public function school(): BelongsTo
    {
        return $this->belongsTo(School::class);
    }
}
