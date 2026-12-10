<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/**
 * Levels: See and Change per DMZ area (user, 2026-12-10). A level that
 * could open an area and was not read-only keeps changing it; "purge"
 * becomes Change on Students.
 */
return new class extends Migration
{
    private const CHANGES = ['sun.schools', 'sun.consoles', 'sun.satellites', 'sun.alerts', 'sun.students', 'sun.levels'];

    public function up(): void
    {
        foreach (DB::table('levels')->get() as $l) {
            $old = json_decode($l->tasks, true) ?: [];
            $new = [];
            foreach ($old as $t) {
                if ($t === 'sun.purge') {
                    $new[] = 'sun.students';
                    if (! $l->read_only) {
                        $new[] = 'sun.students.change';
                    }

                    continue;
                }
                $new[] = $t;
                if (! $l->read_only && in_array($t, self::CHANGES, true) && $t !== 'sun.students') {
                    $new[] = "{$t}.change";
                }
            }
            $seq = (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v;
            DB::table('levels')->where('id', $l->id)->update(['tasks' => json_encode(array_values(array_unique($new))), 'seq' => $seq]);
        }
    }

    public function down(): void {}
};
