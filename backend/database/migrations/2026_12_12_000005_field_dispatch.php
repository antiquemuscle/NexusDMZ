<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Instructor DMZ stage 4, dispatch (KIOSK-001 v1.1 section 6; intent/36
 * decision 28): practical locations, which instructors work where, proposed
 * classes grouped from the students' preferred date and locations, and the
 * notices waiting to go up to NexusLMS (sent in stage 6).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('field_locations', function (Blueprint $t) {
            $t->id();
            $t->string('name', 120);
            $t->boolean('active')->default(true);
            $t->timestamps();
        });
        DB::statement('create unique index field_locations_name on field_locations (lower(name))');

        Schema::create('instructor_locations', function (Blueprint $t) {
            $t->foreignId('instructor_id')->constrained()->cascadeOnDelete();
            $t->foreignId('field_location_id')->constrained()->cascadeOnDelete();
            $t->primary(['instructor_id', 'field_location_id']);
        });

        Schema::create('field_offers', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // off_<ulid>
            $t->string('school_uid', 26);
            $t->string('school_name');
            $t->unsignedBigInteger('course_id');
            $t->string('course_title');
            $t->date('session_date');
            $t->foreignId('field_location_id')->constrained();
            $t->string('status', 12)->default('proposed'); // proposed | claimed | cancelled
            $t->foreignId('instructor_id')->nullable()->constrained()->nullOnDelete(); // who claimed it
            $t->foreignId('field_class_id')->nullable()->constrained()->nullOnDelete();
            $t->timestamp('claimed_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'session_date']);
        });

        Schema::create('field_offer_students', function (Blueprint $t) {
            $t->id();
            $t->foreignId('field_offer_id')->constrained()->cascadeOnDelete();
            $t->foreignId('practical_enrollment_id')->constrained()->cascadeOnDelete();
            $t->string('fit', 30); // EXACT_DATE_LOC1 | EXACT_DATE_BACKUP_LOC | BEST_FIT_DATE_CONSOLIDATED
            $t->unique(['field_offer_id', 'practical_enrollment_id']);
        });

        // What waits to go up to the Sun and on to NexusLMS (delivered in stage 6).
        Schema::create('field_outbox', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 30); // class_set | class_cancelled | result
            $t->foreignId('practical_enrollment_id')->nullable()->constrained()->nullOnDelete();
            $t->jsonb('payload');
            $t->timestamp('sent_at')->nullable();
            $t->timestamps();
            $t->index('sent_at');
        });

        $seq = (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v;
        foreach (DB::table('levels')->whereIn('code', ['OPS', 'EXEC'])->get() as $l) {
            $tasks = array_values(array_unique(array_merge(json_decode($l->tasks, true) ?? [], ['field.dispatch', 'field.dispatch.change'])));
            DB::table('levels')->where('id', $l->id)->update(['tasks' => json_encode($tasks), 'seq' => $seq]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('field_outbox');
        Schema::dropIfExists('field_offer_students');
        Schema::dropIfExists('field_offers');
        Schema::dropIfExists('instructor_locations');
        Schema::dropIfExists('field_locations');
    }
};
