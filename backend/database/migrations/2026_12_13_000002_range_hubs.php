<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 10 (intent/32 decisions 126-140, user 2026-12-13): range hubs by
 * company code.
 *
 * - hubs: each company's approved range hubs (its MSA), kept in the
 *   company's satellite by the LEXaiNOVA console, handed up to the Sun and
 *   sent back down like company links. A hub belongs to one company code
 *   (RETAIL: the Sun's default list); its uid is unique across the cluster.
 * - satellites.company_codes: the codes a satellite is designated to (the
 *   push follows them); hub_cursor: hubs sent to an instructor DMZ.
 * - consoles.hubs / access_rules.hubs: the DMZ administrator allows a
 *   console to keep hubs, the console allows its users.
 * - practical_enrollments.company_code: the EAN's code, for dispatch.
 * - field_locations: on the instructor DMZ, the hubs from the Sun (uid,
 *   code); a place two companies approved is two rows, so a name is unique
 *   only among the old local locations.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('hubs', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // hub_<ulid>
            $t->string('company_code', 10); // 3 letters, or RETAIL
            $t->string('name', 120); // the facility
            $t->string('town', 120)->nullable(); // where it is (user 2026-12-13)
            $t->string('kind', 10)->default('local'); // local, remote
            $t->text('address')->nullable();
            $t->string('msa_reference', 120)->nullable();
            $t->text('note')->nullable();
            $t->string('status', 10)->default('active'); // active, removed
            $t->string('console')->nullable();
            $t->string('origin')->nullable();
            $t->string('created_by')->nullable();
            $t->string('changed_by')->nullable();
            $t->string('removed_by')->nullable();
            $t->text('removed_reason')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamp('state_at', 6);
            $t->boolean('pending_handup')->default(false);
            $t->bigInteger('seq')->default(0);
            $t->timestamps();
            $t->index(['company_code', 'status']);
            $t->index('seq');
        });

        Schema::table('satellites', function (Blueprint $t) {
            $t->jsonb('company_codes')->nullable(); // null: not designated (every code)
            $t->bigInteger('hub_cursor')->default(0);
        });
        Schema::table('consoles', fn (Blueprint $t) => $t->boolean('hubs')->default(false));
        Schema::table('access_rules', fn (Blueprint $t) => $t->boolean('hubs')->default(false));
        Schema::table('practical_enrollments', fn (Blueprint $t) => $t->string('company_code', 10)->nullable());

        Schema::table('field_locations', function (Blueprint $t) {
            $t->string('uid', 40)->nullable()->unique();
            $t->string('company_code', 10)->nullable();
            $t->string('kind', 10)->nullable();
            $t->string('town', 120)->nullable();
            $t->text('address')->nullable();
        });
        DB::statement('drop index if exists field_locations_name');
        DB::statement('create unique index field_locations_name on field_locations (lower(name)) where uid is null');

        // Levels that keep company codes keep the hub lists; levels whose console users link companies may keep hubs.
        $seq = (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v;
        foreach (DB::table('levels')->get() as $l) {
            $tasks = json_decode($l->tasks, true) ?? [];
            $add = [];
            if (in_array('sun.companies', $tasks, true)) {
                $add[] = 'sun.hubs';
            }
            if (in_array('sun.companies.change', $tasks, true)) {
                $add[] = 'sun.hubs.change';
            }
            if (in_array('console.links', $tasks, true)) {
                $add[] = 'console.hubs';
            }
            if ($add) {
                DB::table('levels')->where('id', $l->id)->update(['tasks' => json_encode(array_values(array_unique(array_merge($tasks, $add)))), 'seq' => $seq]);
            }
        }
    }

    public function down(): void
    {
        DB::statement('drop index if exists field_locations_name');
        Schema::table('field_locations', fn (Blueprint $t) => $t->dropColumn(['uid', 'company_code', 'kind', 'town', 'address']));
        DB::statement('create unique index field_locations_name on field_locations (lower(name))');
        Schema::table('practical_enrollments', fn (Blueprint $t) => $t->dropColumn('company_code'));
        Schema::table('access_rules', fn (Blueprint $t) => $t->dropColumn('hubs'));
        Schema::table('consoles', fn (Blueprint $t) => $t->dropColumn('hubs'));
        Schema::table('satellites', fn (Blueprint $t) => $t->dropColumn(['company_codes', 'hub_cursor']));
        Schema::dropIfExists('hubs');
    }
};
