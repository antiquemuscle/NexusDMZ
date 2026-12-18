<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Round 11 (NexusLMS intent/32 decisions 141-150, user 2026-12-17):
 * - school_students.active: each school login's status as NexusLMS last
 *   reported it (student.status), with when, what made it and why;
 * - consoles.students / access_rules.students: the DMZ administrator allows
 *   a console to revoke enrollments and switch students off or on, the
 *   console allows its users (or the level task console.students).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_students', function (Blueprint $t) {
            $t->boolean('active')->default(true);
            $t->timestamp('status_at')->nullable();
            $t->string('status_source', 20)->nullable();
            $t->text('status_reason')->nullable();
            $t->string('status_category', 40)->nullable();
        });
        Schema::table('consoles', fn (Blueprint $t) => $t->boolean('students')->default(false));
        Schema::table('access_rules', fn (Blueprint $t) => $t->boolean('students')->default(false));
    }

    public function down(): void
    {
        Schema::table('access_rules', fn (Blueprint $t) => $t->dropColumn('students'));
        Schema::table('consoles', fn (Blueprint $t) => $t->dropColumn('students'));
        Schema::table('school_students', fn (Blueprint $t) => $t->dropColumn(['active', 'status_at', 'status_source', 'status_reason', 'status_category']));
    }
};
