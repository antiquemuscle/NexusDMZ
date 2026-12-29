<?php

namespace App\Services\Field;

use Illuminate\Support\Carbon;

/**
 * The kiosk's activity list on a result (user, 2026-12-13): what the field
 * apps saw and when (a student checked in, an ID was checked, a release
 * signed, a target photo taken, the instructor signed off, the class
 * closed). It travels with the result to the Sun and NexusLMS, where each
 * entry goes in the enrollment's audit trail, and to consoles.
 *
 * Kept to times and plain facts: sensitive or personal fields (ID numbers,
 * dates of birth, medical or ADA notes, locations, biometrics, secrets)
 * are refused, never stored (intent/32; ADA data never reaches a DMZ).
 */
final class Activity
{
    public const MAX_ENTRIES = 300;

    public const MAX_DETAIL_KEYS = 20;

    /** Detail keys refused anywhere in their name. */
    public const FORBIDDEN = ['ssn', 'social_security', 'dob', 'birth', 'license_no', 'licence_no', 'ltc_licence_no', 'dl_number', 'id_number', 'passport',
        'medical', 'diagnos', 'ada', 'accommodation', 'disab', 'health', 'lat', 'lng', 'lon', 'gps', 'geo', 'location_coords', 'address',
        'biometric', 'face', 'fingerprint', 'signature_image', 'password', 'secret', 'token', 'pin', 'otp', 'totp', 'phone', 'email'];

    /** @return array<string, string> errors by field, empty when the list is fine */
    public static function check(mixed $activity, string $prefix): array
    {
        if ($activity === null) {
            return [];
        }
        if (! is_array($activity) || ! array_is_list($activity)) {
            return [$prefix => 'A list of {event, at, detail} entries.'];
        }
        if (count($activity) > self::MAX_ENTRIES) {
            return [$prefix => 'At most '.self::MAX_ENTRIES.' entries.'];
        }
        $errors = [];
        foreach ($activity as $n => $a) {
            $at = "{$prefix}.{$n}";
            if (! is_array($a) || ! is_string($a['event'] ?? null) || ! preg_match('/^[a-z][a-z0-9_.]{1,59}$/', $a['event'])) {
                $errors["{$at}.event"] = 'An event name in lower case (letters, digits, _ and .), up to 60 characters.';

                continue;
            }
            if (! is_string($a['at'] ?? null) || ! self::time($a['at'])) {
                $errors["{$at}.at"] = 'An ISO 8601 time with its offset.';
            }
            if (isset($a['app']) && (! is_string($a['app']) || mb_strlen($a['app']) > 40)) {
                $errors["{$at}.app"] = 'The app that saw it, up to 40 characters.';
            }
            $detail = $a['detail'] ?? [];
            if (! is_array($detail) || ($detail !== [] && array_is_list($detail)) || count($detail) > self::MAX_DETAIL_KEYS) {
                $errors["{$at}.detail"] = 'An object of up to '.self::MAX_DETAIL_KEYS.' plain values.';

                continue;
            }
            foreach ($detail as $key => $v) {
                $k = strtolower((string) $key);
                if (! preg_match('/^[a-z][a-z0-9_]{0,39}$/', $k)) {
                    $errors["{$at}.detail.{$key}"] = 'A key in lower case (letters, digits, _), up to 40 characters.';
                } elseif (self::forbidden($k)) {
                    $errors["{$at}.detail.{$key}"] = 'Not allowed: sensitive or personal data never goes to a DMZ.';
                } elseif (! (is_null($v) || is_bool($v) || is_int($v) || is_float($v) || (is_string($v) && mb_strlen($v) <= 500))) {
                    $errors["{$at}.detail.{$key}"] = 'A plain value (text up to 500 characters, a number, true/false or null).';
                }
            }
        }

        return $errors;
    }

    /** The list as stored: times in UTC, only the known fields. */
    public static function clean(?array $activity): ?array
    {
        if ($activity === null) {
            return null;
        }

        return array_map(fn (array $a) => array_filter([
            'event' => $a['event'],
            'at' => Carbon::parse($a['at'])->utc()->toIso8601ZuluString(),
            'app' => $a['app'] ?? null,
            'detail' => ($a['detail'] ?? []) ?: null,
        ], fn ($v) => $v !== null), $activity);
    }

    private static function forbidden(string $key): bool
    {
        $parts = explode('_', $key);
        foreach (self::FORBIDDEN as $f) {
            // Whole words for the short ones (so "plate" or "at" pass), anywhere for the rest.
            if (strlen($f) <= 3 ? in_array($f, $parts, true) : str_contains($key, $f)) {
                return true;
            }
        }

        return false;
    }

    private static function time(string $s): bool
    {
        if (! preg_match('/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}(:\d{2}(\.\d+)?)?(Z|[+-]\d{2}:?\d{2})$/', $s)) {
            return false;
        }
        try {
            Carbon::parse($s);

            return true;
        } catch (\Throwable) {
            return false;
        }
    }
}
