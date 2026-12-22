<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Person extends Model
{
    protected $table = 'people';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['merged_at' => 'datetime'];
    }

    public function contacts(): HasMany
    {
        return $this->hasMany(PersonContact::class);
    }

    public function schoolStudents(): HasMany
    {
        return $this->hasMany(SchoolStudent::class);
    }

    public function name(): string
    {
        return trim($this->first_name.' '.$this->last_name);
    }
}
