<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** A DMZ-wide setting, such as the never-change field keys (decision 72). */
class Setting extends Model
{
    public const NEVER_CHANGE = 'never_change_keys';

    protected $primaryKey = 'key';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['value' => 'array'];
    }

    public static function get(string $key, mixed $default = null): mixed
    {
        return self::find($key)?->value ?? $default;
    }

    public static function put(string $key, mixed $value): void
    {
        self::updateOrCreate(['key' => $key], ['value' => $value]);
    }
}
