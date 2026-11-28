<?php

namespace App\Support;

/**
 * How the DMZ compares people (intent/32 decision 32): names ignore case
 * and spacing; emails are compared lower-case; phones as digits only, with
 * the country code +1 assumed when missing.
 */
final class Normalize
{
    public static function name(?string $name): string
    {
        $name = mb_strtolower(trim((string) $name));

        return (string) preg_replace('/\s+/u', ' ', $name);
    }

    public static function email(?string $email): ?string
    {
        $email = mb_strtolower(trim((string) $email));

        return $email !== '' && str_contains($email, '@') ? $email : null;
    }

    /** Digits only, with a country code: 10 digits get "1" (North America). */
    public static function phone(?string $phone): ?string
    {
        $digits = preg_replace('/\D+/', '', (string) $phone);
        if ($digits === '' || strlen($digits) < 7) {
            return null;
        }
        if (strlen($digits) === 10) {
            $digits = '1'.$digits;
        }

        return $digits;
    }
}
