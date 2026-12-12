<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

/** OPS and EXEC see the practical enrollments on the instructor DMZ (stage 2). */
return new class extends Migration
{
    public function up(): void
    {
        $seq = (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v;
        foreach (DB::table('levels')->whereIn('code', ['OPS', 'EXEC'])->get() as $l) {
            $tasks = array_values(array_unique(array_merge(json_decode($l->tasks, true) ?? [], ['field.enrollments'])));
            DB::table('levels')->where('id', $l->id)->update(['tasks' => json_encode($tasks), 'seq' => $seq]);
        }
    }

    public function down(): void {}
};
