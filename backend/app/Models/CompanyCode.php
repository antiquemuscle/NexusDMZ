<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * A company code (round 8, intent/32 decisions 116-119): the first 3
 * letters of an EAN, and the company_id it stands for. Kept at the Sun.
 */
class CompanyCode extends Model
{
    protected $guarded = ['id'];

    /** The code an EAN carries: its first 3 characters when they are letters, upper-cased; else none. */
    public static function fromEan(?string $ean): ?string
    {
        $ean = trim((string) $ean);

        return preg_match('/^[A-Za-z]{3}/', $ean) ? strtoupper(substr($ean, 0, 3)) : null;
    }

    /** @return list<string> the codes mapped to these companies */
    public static function codesFor(array $companyIds): array
    {
        return $companyIds === [] ? [] : static::whereIn('company_id', $companyIds)->orderBy('code')->pluck('code')->all();
    }
}
