<?php

namespace App\Support;

/** Which kind of DMZ this is (config/dmz.php). */
final class DmzKind
{
    public static function isInstructor(): bool
    {
        return config('dmz.kind') === 'instructor';
    }
}
