<?php

namespace App\Services\Enroll;

/**
 * Checks a profile value against its field definition, as NexusLMS does
 * (nexusdmz docs/api/enrollments.md 5.1).
 *
 * Best guess first (user, 2026-12-19, onboarding orders refused for "SR",
 * "TEXAS" and phone punctuation): normalize() returns the value in the
 * field's own spelling when it can be worked out without guessing between
 * two answers: options matched without regard to case, spaces or dots, a
 * full state name for its code, phones, SSNs, ZIPs and dates in their
 * shapes, yes/no words. Anything it cannot work out is a problem, and the
 * line goes to review (never a value in the reason).
 */
final class FieldRules
{
    public static function empty(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [] || (is_string($v) && trim($v) === '');
    }

    /** The reason a value is wrong, or null. */
    public static function problem(array $field, mixed $v): ?string
    {
        return self::normalize($field, $v)[1];
    }

    /**
     * @return array{0: mixed, 1: ?string} the value in the field's own form, and the reason it can't be (then the value is null)
     */
    public static function normalize(array $field, mixed $v): array
    {
        $label = $field['label'] ?? $field['key'];
        $options = array_map('strval', (array) ($field['options'] ?? []));
        if (! empty($field['acknowledgement'])) {
            return self::truthy($v) === true ? [true, null] : [null, "{$label} is a statement the student confirms: send true only when they ticked it."];
        }

        return match ($field['type'] ?? 'text') {
            'yes_no' => ($b = self::truthy($v)) === null ? [null, "{$label} must be true or false."] : [$b, null],
            'multi_choice' => self::many($v, $options, $label),
            'choice' => ($o = self::option($v, $options)) === null ? [null, "{$label} must be one of its options."] : [$o, null],
            'date' => ($d = self::date($v)) === null ? [null, "{$label} must be a date (YYYY-MM-DD)."] : [$d, null],
            default => self::text($field, $v, $label),
        };
    }

    /** true / false from a boolean or a yes/no word; null when it is neither. */
    public static function truthy(mixed $v): ?bool
    {
        if (is_bool($v)) {
            return $v;
        }
        if (is_int($v) && in_array($v, [0, 1], true)) {
            return $v === 1;
        }
        if (! is_string($v)) {
            return null;
        }

        return match (mb_strtolower(trim($v))) {
            'true', 'yes', 'y', '1', 'si', 'sí' => true,
            'false', 'no', 'n', '0' => false,
            default => null,
        };
    }

    /** The option a value names: exactly, then ignoring case, spaces and dots, then a state name for its code. */
    public static function option(mixed $v, array $options): ?string
    {
        if (! is_scalar($v) || is_bool($v)) {
            return null;
        }
        $s = trim(preg_replace('/\s+/u', ' ', (string) $v));
        if (in_array($s, $options, true)) {
            return $s;
        }
        $key = fn (string $x) => mb_strtolower(preg_replace('/[\s.]+/u', '', $x));
        $hits = array_values(array_filter($options, fn ($o) => $key($o) === $key($s)));
        if (count($hits) === 1) {
            return $hits[0];
        }
        if ($hits === [] && ($code = States::code($s)) !== null) {
            $hits = array_values(array_filter($options, fn ($o) => strtoupper($o) === $code));
            if (count($hits) === 1) {
                return $hits[0];
            }
        }

        return null;
    }

    /** @return array{0: ?array, 1: ?string} */
    private static function many(mixed $v, array $options, string $label): array
    {
        if (is_string($v)) {
            $v = array_values(array_filter(array_map('trim', preg_split('/[,;|]/', $v)), fn ($x) => $x !== ''));
        }
        if (! is_array($v)) {
            return [null, "{$label} must be a list of its options."];
        }
        $out = [];
        foreach ($v as $one) {
            if (($o = self::option($one, $options)) === null) {
                return [null, "{$label} must be a list of its options."];
            }
            $out[] = $o;
        }

        return [array_values(array_unique($out)), null];
    }

    /**
     * YYYY-MM-DD from that form, YYYY/MM/DD, a date-time, or US MM/DD/YYYY
     * (dashes or dots too). Two-digit years are not guessed.
     */
    public static function date(mixed $v): ?string
    {
        if (! is_string($v)) {
            return null;
        }
        $s = trim($v);
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})[-\/.](\d{1,2})(?:[T ][\d:.]+(?:Z|[+-]\d{2}:?\d{2})?)?$/', $s, $m)) {
            [$y, $mo, $d] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } elseif (preg_match('/^(\d{1,2})[-\/.](\d{1,2})[-\/.](\d{4})$/', $s, $m)) {
            [$mo, $d, $y] = [(int) $m[1], (int) $m[2], (int) $m[3]];
        } else {
            return null;
        }

        return checkdate($mo, $d, $y) ? sprintf('%04d-%02d-%02d', $y, $mo, $d) : null;
    }

    /** (###)###-#### from any punctuation, a leading 1 dropped; null when it isn't a US number. */
    public static function phone(mixed $v): ?string
    {
        if (! is_scalar($v) || is_bool($v) || ! preg_match('/^[\d\s().+\-]+$/', trim((string) $v))) {
            return null;
        }
        $d = preg_replace('/\D/', '', (string) $v);
        if (strlen($d) === 11 && $d[0] === '1') {
            $d = substr($d, 1);
        }

        return strlen($d) === 10 ? '('.substr($d, 0, 3).')'.substr($d, 3, 3).'-'.substr($d, 6) : null;
    }

    /** @return array{0: ?string, 1: ?string} */
    private static function text(array $field, mixed $v, string $label): array
    {
        if (! is_scalar($v) || is_bool($v)) {
            return [null, "{$label} must be text of at most 500 characters."];
        }
        $s = trim((string) $v);
        if (mb_strlen($s) > 500) {
            return [null, "{$label} must be text of at most 500 characters."];
        }
        $digits = preg_replace('/\D/', '', $s);

        switch ($field['format'] ?? null) {
            case 'ssn':
                return strlen($digits) === 9 && preg_match('/^[\d\s.\-]+$/', $s)
                    ? [substr($digits, 0, 3).'-'.substr($digits, 3, 2).'-'.substr($digits, 5), null]
                    : [null, "{$label} must be ###-##-####."];
            case 'zip':
                // A ZIP that lost its leading zero in a spreadsheet (4 or 8 digits) gets it back.
                if (! preg_match('/^[\d\s\-]+$/', $s) || ! in_array(strlen($digits), [4, 5, 8, 9], true)) {
                    return [null, "{$label} must be ##### or #####-####."];
                }
                $z = str_pad($digits, strlen($digits) > 5 ? 9 : 5, '0', STR_PAD_LEFT);

                return [strlen($z) === 9 ? substr($z, 0, 5).'-'.substr($z, 5) : $z, null];
            case 'phone':
                return ($p = self::phone($s)) === null ? [null, "{$label} must be (###)###-####."] : [$p, null];
            default:
                return [$s, null];
        }
    }
}
