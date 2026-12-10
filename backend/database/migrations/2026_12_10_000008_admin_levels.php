<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Admin levels (user, 2026-12-10; intent/32 decision 48): seven tiers set
 * on the Sun, aligned with the LEXaiNOVA consoles' DaVinci roles (Hal's
 * AEA-ARCH-MASTER-001 / BUS-001 v2.0), with Executive and Ops split. Each
 * level is a list of tasks: the Sun's admin pages and the console
 * permissions. The list is configurable and pushed to every satellite.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('levels', function (Blueprint $t) {
            $t->id();
            $t->string('code', 20)->unique();
            $t->string('name');
            $t->string('persona')->nullable();
            $t->string('domain', 20);        // CLIENT | AUX_INSTRUCTOR | EXEC_OPS
            $t->unsignedSmallInteger('rank');
            $t->string('scope')->nullable(); // its scope boundary, as Hal's table words it
            $t->boolean('read_only')->default(false);
            $t->jsonb('tasks');
            $t->unsignedBigInteger('seq')->default(0);
            $t->timestamps();
        });
        Schema::table('users', fn (Blueprint $t) => $t->string('level', 20)->nullable());
        Schema::table('access_rules', fn (Blueprint $t) => $t->string('level', 20)->nullable());

        $console = ['console.questions', 'console.reports', 'console.invitations', 'console.seats', 'console.links'];
        $sun = ['sun.overview', 'sun.reports', 'sun.schools', 'sun.consoles', 'sun.satellites', 'sun.enrollments', 'sun.alerts', 'sun.students', 'sun.purge', 'sun.audit'];
        $levels = [
            ['C-L1', 'Client Tier 1', 'Technician / Client Admin', 'CLIENT', 1, 'Own client satellite only; no AeA cost view', false, ['console.invitations']],
            ['C-L2', 'Client Tier 2', 'External Auditor / Regulator', 'CLIENT', 2, 'Own client satellite or oversight view; read-only', true, array_merge(array_diff($sun, ['sun.purge']), ['console.questions', 'console.reports'])], // reads everything (decision 49), changes nothing
            ['C-L3', 'Client Tier 3', 'Group Manager', 'CLIENT', 3, 'Own client satellite, assigned groups only', false, ['console.invitations', 'console.seats', 'console.reports']],
            ['C-L4', 'Client Tier 4', 'Corporate Sponsor (Client Executive)', 'CLIENT', 4, 'Own client satellite, own company only', false, $console],
            ['AUX-INST', 'Auxiliary Instructor', 'Instructors, internal and external', 'AUX_INSTRUCTOR', 5, 'Assigned cohorts only; no vendor costs or unassigned clients', false, ['console.questions']],
            ['OPS', 'Ops Admin', 'Runs the DMZs day to day', 'EXEC_OPS', 6, 'Every school and satellite', false, array_merge($sun, $console)],
            ['EXEC', 'Executive Director', 'Hal, Luis, Wes', 'EXEC_OPS', 7, 'Every school and satellite', false, array_merge($sun, ['sun.levels'], $console)],
        ];
        $seq = (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v;
        foreach ($levels as [$code, $name, $persona, $domain, $rank, $scope, $ro, $tasks]) {
            DB::table('levels')->insert(['code' => $code, 'name' => $name, 'persona' => $persona, 'domain' => $domain, 'rank' => $rank, 'scope' => $scope,
                'read_only' => $ro, 'tasks' => json_encode($tasks), 'seq' => $seq, 'created_at' => now(), 'updated_at' => now()]);
        }
        // Existing admins keep what they could do: managers did everything (Executive), auditors read everything (Client Tier 2 has the read pages).
        DB::table('users')->where('role', 'auditor')->update(['level' => 'C-L2']);
        DB::table('users')->where(fn ($q) => $q->where('role', '!=', 'auditor')->orWhereNull('role'))->update(['level' => 'EXEC']);
    }

    public function down(): void
    {
        Schema::table('access_rules', fn (Blueprint $t) => $t->dropColumn('level'));
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('level'));
        Schema::dropIfExists('levels');
    }
};
