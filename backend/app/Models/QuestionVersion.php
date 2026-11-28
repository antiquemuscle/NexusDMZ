<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

class QuestionVersion extends Model
{
    protected $table = 'question_versions';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['content' => 'array'];
    }
}
