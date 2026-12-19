<?php

namespace App\Services\Enroll;

/** US states and territories by name, for best-guess intake (user, 2026-12-19): "TEXAS", "Texas" → TX. */
final class States
{
    public const NAMES = [
        'AL' => 'Alabama', 'AK' => 'Alaska', 'AZ' => 'Arizona', 'AR' => 'Arkansas', 'CA' => 'California',
        'CO' => 'Colorado', 'CT' => 'Connecticut', 'DE' => 'Delaware', 'DC' => 'District of Columbia',
        'FL' => 'Florida', 'GA' => 'Georgia', 'HI' => 'Hawaii', 'ID' => 'Idaho', 'IL' => 'Illinois',
        'IN' => 'Indiana', 'IA' => 'Iowa', 'KS' => 'Kansas', 'KY' => 'Kentucky', 'LA' => 'Louisiana',
        'ME' => 'Maine', 'MD' => 'Maryland', 'MA' => 'Massachusetts', 'MI' => 'Michigan', 'MN' => 'Minnesota',
        'MS' => 'Mississippi', 'MO' => 'Missouri', 'MT' => 'Montana', 'NE' => 'Nebraska', 'NV' => 'Nevada',
        'NH' => 'New Hampshire', 'NJ' => 'New Jersey', 'NM' => 'New Mexico', 'NY' => 'New York',
        'NC' => 'North Carolina', 'ND' => 'North Dakota', 'OH' => 'Ohio', 'OK' => 'Oklahoma', 'OR' => 'Oregon',
        'PA' => 'Pennsylvania', 'RI' => 'Rhode Island', 'SC' => 'South Carolina', 'SD' => 'South Dakota',
        'TN' => 'Tennessee', 'TX' => 'Texas', 'UT' => 'Utah', 'VT' => 'Vermont', 'VA' => 'Virginia',
        'WA' => 'Washington', 'WV' => 'West Virginia', 'WI' => 'Wisconsin', 'WY' => 'Wyoming',
        'PR' => 'Puerto Rico', 'GU' => 'Guam', 'VI' => 'Virgin Islands', 'AS' => 'American Samoa',
        'MP' => 'Northern Mariana Islands',
    ];

    /** The code for a state's code or full name (any case, spaces and dots ignored); null when it is neither. */
    public static function code(string $s): ?string
    {
        $key = fn (string $x) => mb_strtolower(preg_replace('/[\s.]+/u', '', $x));
        $k = $key($s);
        if ($k === '') {
            return null;
        }
        foreach (self::NAMES as $code => $name) {
            if ($k === strtolower($code) || $k === $key($name) || $k === $key('State of '.$name)) {
                return $code;
            }
        }

        return null;
    }
}
