<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Practical data flow review (Hal's agent, user 2026-12-26):
 * - field_offer_students.done_at: the student's part of a dispatched class
 *   is over and NexusLMS was told (class_done), once;
 * - the student's email is no longer kept: the instructor DMZ never emails
 *   students, so only first and last name stay.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_offer_students', function (Blueprint $t) {
            $t->timestamp('done_at')->nullable();
        });
        DB::statement("update practical_enrollments set student = student - 'email' where jsonb_exists(student, 'email')");
    }

    public function down(): void
    {
        Schema::table('field_offer_students', fn (Blueprint $t) => $t->dropColumn('done_at'));
    }
};
