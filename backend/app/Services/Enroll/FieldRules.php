<?php

namespace App\Services\Enroll;

/**
 * Checks a profile value against its field definition, as NexusLMS does
 * (nexusdmz docs/api/enrollments.md 5.1). Returns null when it is fine,
 * or the reason (never the value).
 */
final class FieldRules
{
    public static function empty(mixed $v): bool
    {
        return $v === null || $v === '' || $v === [] || (is_string($v) && trim($v) === '');
    }

    public static function problem(array $field, mixed $v): ?string
    {
        $label = $field['label'] ?? $field['key'];
        $options = array_map('strval', (array) ($field['options'] ?? []));
        if (! empty($field['acknowledgement']) && $v !== true) {
            return "{$label} is a statement the student confirms: send true only when they ticked it.";
        }

        return match ($field['type'] ?? 'text') {
            'yes_no' => is_bool($v) ? null : "{$label} must be true or false.",
            'multi_choice' => is_array($v) && array_diff(array_map('strval', $v), $options) === [] ? null : "{$label} must be a list of its options.",
            'choice' => is_scalar($v) && in_array((string) $v, $options, true) ? null : "{$label} must be one of its options.",
            'date' => is_string($v) && preg_match('/^\d{4}-\d{2}-\d{2}$/', $v) && checkdate((int) substr($v, 5, 2), (int) substr($v, 8, 2), (int) substr($v, 0, 4)) ? null : "{$label} must be a date (YYYY-MM-DD).",
            default => self::text($field, $v, $label),
        };
    }

    private static function text(array $field, mixed $v, string $label): ?string
    {
        if (! is_scalar($v) || mb_strlen((string) $v) > 500) {
            return "{$label} must be text of at most 500 characters.";
        }
        $digits = preg_replace('/\D/', '', (string) $v);

        return match ($field['format'] ?? null) {
            'ssn' => strlen($digits) === 9 ? null : "{$label} must be ###-##-####.",
            'zip' => in_array(strlen($digits), [5, 9], true) ? null : "{$label} must be ##### or #####-####.",
            'phone' => strlen($digits) === 10 || (strlen($digits) === 11 && $digits[0] === '1') ? null : "{$label} must be (###)###-####.",
            default => null,
        };
    }
}
