<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instructor DMZ stage 2 (intent/36, intent/32 decision 125): practical
 * enrollments, each with its course bundle (the practical lessons and their
 * items) and the student's preferred date and locations. NexusLMS sends
 * them to the Sun; the Sun pushes them only to instructor DMZs, never to a
 * satellite. The same table holds them on the Sun and on the instructor DMZ.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('practical_enrollments', function (Blueprint $t) {
            $t->id();
            $t->string('school_uid', 26);
            $t->string('school_name');
            $t->unsignedBigInteger('lms_enrollment_id');
            $t->string('code', 20)->unique(); // the practical code the student shows (QR)
            $t->string('status', 12)->default('open'); // open | closed | withdrawn
            $t->string('customer_id', 64)->nullable(); // set in the course (decision 26)
            $t->jsonb('student'); // first_name, last_name, email (decision 25); nothing else
            $t->jsonb('course'); // id, title
            $t->jsonb('lessons'); // the practical lessons with version, items, required documents
            $t->string('bundle_hash', 64);
            $t->jsonb('preferences')->nullable(); // preferred_date, alternate_date, locations, entered_by, updated_at
            $t->unsignedBigInteger('seq')->index(); // Sun: its change position; instructor DMZ: the Sun's position received
            $t->timestamp('lms_updated_at')->nullable();
            $t->timestamps();
            $t->unique(['school_uid', 'lms_enrollment_id']);
        });

        // On the Sun: which DMZs are instructor DMZs, and how far each has received.
        Schema::table('satellites', function (Blueprint $t) {
            $t->string('kind', 12)->default('satellite'); // satellite | instructor
            $t->unsignedBigInteger('practical_cursor')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('satellites', fn (Blueprint $t) => $t->dropColumn(['kind', 'practical_cursor']));
        Schema::dropIfExists('practical_enrollments');
    }
};
