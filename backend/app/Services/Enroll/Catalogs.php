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
    public const INDEPENDENT = 'INDEPENDENT';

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
        unset($companies[self::INDEPENDENT]);
        ksort($companies);

        return [
            'format_version' => '1',
            'updated_at' => $catalogs->max('received_at')?->toIso8601ZuluString(),
            'schools' => $catalogs->map(fn (Catalog $c) => [
                'school_id' => $c->school->uid,
                'name' => $c->school->name,
                'courses' => array_values($c->data['courses'] ?? []),
                'packages' => array_values($c->data['packages'] ?? []),
                'fields' => array_values($c->data['fields'] ?? []),
            ])->values()->all(),
            'companies' => [...array_values($companies), ['company_id' => self::INDEPENDENT, 'name' => 'Independent student']],
        ];
    }

    /** The company IDs a school's lines may name (INDEPENDENT always). @return list<string> */
    public function companyIds(Catalog $catalog): array
    {
        return array_values(array_unique([
            self::INDEPENDENT,
            ...array_column($catalog->data['companies'] ?? [], 'company_id'),
            ...array_filter(array_column($catalog->data['groups'] ?? [], 'company_id')),
        ]));
    }
}
