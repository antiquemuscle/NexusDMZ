<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A place practicals are taught: a range hub from the Sun (uid, company code; round 10), or a local location from before hubs. */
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

    /** A local location (before hubs) by name. */
    public static function byName(string $name): ?self
    {
        return self::whereNull('uid')->whereRaw('lower(name) = ?', [mb_strtolower(trim($name))])->first();
    }

    /** The name with its company code (one place approved by two companies is two hubs). */
    public function label(): string
    {
        $name = $this->town ? "{$this->name}, {$this->town}" : $this->name;

        return $this->company_code ? "{$name} ({$this->company_code})" : $name;
    }
}
