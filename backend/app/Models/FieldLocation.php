<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A place practicals are taught (Operations' list; the names match NexusLMS School Settings). */
class FieldLocation extends Model
{
    protected $guarded = ['id'];

    protected $attributes = ['active' => true];

    protected function casts(): array
    {
        return ['active' => 'boolean'];
    }

    public function instructors()
    {
        return $this->belongsToMany(Instructor::class, 'instructor_locations');
    }

    public static function byName(string $name): ?self
    {
        return self::whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }
}
