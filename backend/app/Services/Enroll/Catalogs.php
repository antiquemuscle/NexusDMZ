<?php

namespace App\Services\Enroll;

use App\Models\Catalog;
use App\Models\Company;
use App\Models\Platform;
use App\Models\School;

/**
 * School catalogs in the cluster (round 3 stage 1, decision 62). NexusLMS
 * sends each connected school's catalog to the Sun; the Sun pushes it to
 * the satellites holding that school; a satellite serves it to platforms.
 *
 * A catalog (as NexusLMS sends it): courses [{id, title, state_course_id}],
 * packages [{id, title, course_ids}], fields [profile field definitions],
 * groups [{name, company_id}], unpublished_course_ids, unpublished_package_ids.
 * The Sun adds companies [{company_id, name}] from its company list.
 */
class Catalogs
{
    /**
     * The reserved "no sponsoring company" value (decision 76). RETAIL
     * replaced INDEPENDENT (user 2026-12-10, NexusLMS intent/34 decision 10);
     * the old spelling is still accepted on input and read as RETAIL.
     */
    public const RETAIL = 'RETAIL';

    public const OLD_RETAIL = 'INDEPENDENT';

    /** A company ID as given: empty or the old spelling = RETAIL. */
    public static function company(?string $companyId): string
    {
        $c = trim((string) $companyId);

        return $c === '' || in_array(strtoupper($c), [self::RETAIL, self::OLD_RETAIL], true) ? self::RETAIL : $c;
    }

    public static function isRetail(?string $companyId): bool
    {
        return self::company($companyId) === self::RETAIL;
    }

    /** @return bool whether it changed */
    public function store(School $school, array $data): bool
    {
        $hash = hash('sha256', json_encode($data));
        $catalog = Catalog::firstOrNew(['school_id' => $school->id]);
        if ($catalog->exists && $catalog->hash === $hash) {
            $catalog->forceFill(['received_at' => now()])->save();

            return false;
        }
        $catalog->fill(['data' => $data, 'hash' => $hash, 'received_at' => now()])->save();

        return true;
    }

    /** The catalog as the Sun pushes it: the school's own, plus the Sun's company names. */
    public function forPush(Catalog $catalog): array
    {
        $ids = collect($catalog->data['groups'] ?? [])->pluck('company_id')->filter()->unique()->values();
        $names = Company::whereIn('company_id', $ids)->pluck('name', 'company_id');

        return $catalog->data + ['companies' => $ids->map(fn ($id) => ['company_id' => $id, 'name' => $names[$id]
            ?? collect($catalog->data['groups'])->firstWhere('company_id', $id)['name'] ?? $id])->all()];
    }

    /** GET /v1/enroll/catalog: every allowed school with a catalog, and their companies. */
    public function forPlatform(Platform $platform): array
    {
        $catalogs = Catalog::with('school')->whereIn('school_id', $platform->schoolIds())->get()->sortBy(fn ($c) => $c->school->name);
        $companies = [];
        foreach ($catalogs as $c) {
            foreach ($c->data['companies'] ?? [] as $co) {
                $companies[$co['company_id']] ??= ['company_id' => $co['company_id'], 'name' => $co['name']];
            }
            foreach ($c->data['groups'] ?? [] as $g) {
                if (! empty($g['company_id'])) {
                    $companies[$g['company_id']] ??= ['company_id' => $g['company_id'], 'name' => $g['name']];
                }
            }
        }
        unset($companies[self::RETAIL], $companies[self::OLD_RETAIL]);
        ksort($companies);

        return [
            'format_version' => '1',
            'updated_at' => $catalogs->max('received_at')?->toIso8601ZuluString(),
            'schools' => $catalogs->map(fn (Catalog $c) => [
                'school_id' => $c->school->uid,
                'slug' => $c->data['school']['slug'] ?? null, // the wire key in AEA-REF-ROUTE-001 (2026-12-13)
                'name' => $c->school->name,
                'courses' => array_values($c->data['courses'] ?? []),
                'packages' => array_values($c->data['packages'] ?? []),
                'fields' => array_values($c->data['fields'] ?? []),
            ])->values()->all(),
            'companies' => [...array_values($companies), ['company_id' => self::RETAIL, 'name' => 'Retail (no sponsoring company)']],
        ];
    }

    /** The company IDs a school's lines may name (RETAIL always). @return list<string> */
    public function companyIds(Catalog $catalog): array
    {
        return array_values(array_unique([
            self::RETAIL,
            ...array_column($catalog->data['companies'] ?? [], 'company_id'),
            ...array_filter(array_column($catalog->data['groups'] ?? [], 'company_id')),
        ]));
    }
}
