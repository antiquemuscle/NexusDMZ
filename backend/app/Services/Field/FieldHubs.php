<?php

namespace App\Services\Field;

use App\Models\AuditEntry;
use App\Models\FieldLocation;
use Illuminate\Support\Facades\DB;

/**
 * On the instructor DMZ (intent/32 round 10, decision 133): the range hubs
 * the Sun sends become the dispatch locations, each with its company code.
 * Instructors are still assigned to hubs here. A hub the company dropped
 * is no longer used for new classes; classes already claimed there stay
 * (decision 136).
 */
class FieldHubs
{
    /** @return int hubs changed */
    public static function fromSun(array $hubs): int
    {
        $changed = 0;
        DB::transaction(function () use ($hubs, &$changed) {
            foreach ($hubs as $h) {
                $loc = FieldLocation::firstOrNew(['uid' => $h['hub_id']]);
                $loc->fill([
                    'name' => $h['name'], 'town' => $h['town'] ?? null, 'company_code' => strtoupper((string) $h['company_code']), 'kind' => $h['kind'] ?? null,
                    'address' => $h['address'] ?? null, 'active' => ($h['status'] ?? 'active') === 'active',
                ]);
                if (! $loc->isDirty()) {
                    continue;
                }
                $new = ! $loc->exists;
                $retired = $loc->exists && $loc->isDirty('active') && ! $loc->active;
                $loc->save();
                $changed++;
                AuditEntry::record($new ? 'hub_received' : ($retired ? 'hub_dropped' : 'hub_updated'), "hub {$loc->uid}",
                    ['code' => $loc->company_code, 'name' => $loc->name, 'active' => $loc->active], 'the Sun');
            }
        });

        return $changed;
    }
}
