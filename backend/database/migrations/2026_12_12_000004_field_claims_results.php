<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Instructor DMZ stage 3 (instructor API 4.2-4.7): lookups, classes
 * (whole-session claims), lesson claims, results and their files.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instructors', fn (Blueprint $t) => $t->timestamp('lookup_locked_at')->nullable());

        // Every lookup, found or not: ten misses in an hour lock the instructor's lookups.
        Schema::create('field_lookups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('instructor_id')->constrained()->cascadeOnDelete();
            $t->boolean('found');
            $t->timestamp('created_at')->useCurrent();
            $t->index(['instructor_id', 'created_at']);
        });

        // A class claimed at once (POST /sessions); "session" in the API.
        Schema::create('field_classes', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // ses_<ulid>
            $t->foreignId('instructor_id')->constrained()->cascadeOnDelete();
            $t->string('label')->nullable();
            $t->date('session_date');
            $t->timestamp('expires_at');
            $t->timestamp('released_at')->nullable();
            $t->timestamps();
        });

        Schema::create('field_claims', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // clm_<ulid>
            $t->foreignId('practical_enrollment_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lesson_id');
            $t->unsignedInteger('version'); // the lesson version claimed
            $t->unsignedInteger('attempt');
            $t->foreignId('instructor_id')->constrained()->cascadeOnDelete();
            $t->foreignId('field_class_id')->nullable()->constrained()->nullOnDelete();
            $t->string('status', 12)->default('active'); // active | completed (results arrived) | released
            $t->timestamp('expires_at');
            $t->timestamp('released_at')->nullable();
            $t->string('released_by')->nullable();
            $t->timestamps();
            $t->index(['practical_enrollment_id', 'lesson_id']);
            $t->index(['instructor_id', 'status']);
        });
        // One live claim per lesson (Hal Q5): an expired one is released before a new claim.
        DB::statement("create unique index field_claims_one_active on field_claims (practical_enrollment_id, lesson_id) where status = 'active'");

        Schema::create('field_results', function (Blueprint $t) {
            $t->id();
            $t->uuid('uid')->unique(); // the device's result_id
            $t->foreignId('field_claim_id')->constrained()->cascadeOnDelete();
            $t->foreignId('practical_enrollment_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lesson_id');
            $t->unsignedInteger('version');
            $t->unsignedInteger('attempt');
            $t->foreignId('instructor_id')->constrained()->cascadeOnDelete();
            $t->string('instructor_name');
            $t->string('instructor_licence', 40)->nullable(); // stamped on every result
            $t->string('kind', 12); // attempt | correction
            $t->uuid('corrects')->nullable();
            $t->text('reason')->nullable();
            $t->timestamp('assessed_at');
            $t->jsonb('values');
            $t->string('grade', 16); // pass | retest_needed | dismissed (the kiosk grades)
            $t->boolean('safety_dismissal')->default(false);
            $t->jsonb('items_missing'); // required items with no value
            $t->jsonb('mismatches'); // values that don't agree with the grade (decision 23)
            $t->string('body_hash', 64);
            $t->string('status', 20)->default('received'); // received | filed | at_sun | recorded | awaiting_approval | refused
            $t->string('outcome', 16)->nullable(); // once recorded: passed | retest_needed | held
            $t->text('refusal_reason')->nullable();
            $t->timestamp('recorded_at')->nullable();
            $t->boolean('certificate_issued')->default(false);
            $t->timestamps();
            $t->index(['practical_enrollment_id', 'lesson_id']);
        });

        Schema::create('field_files', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // fil_<ulid>
            $t->foreignId('field_result_id')->constrained()->cascadeOnDelete();
            $t->string('file_ref', 120);
            $t->string('document_type', 64);
            $t->string('filename');
            $t->string('content_type', 40);
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64)->index();
            $t->string('path')->nullable(); // set once the bytes are here
            $t->timestamp('received_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('field_files');
        Schema::dropIfExists('field_results');
        Schema::dropIfExists('field_claims');
        Schema::dropIfExists('field_classes');
        Schema::dropIfExists('field_lookups');
        Schema::table('instructors', fn (Blueprint $t) => $t->dropColumn('lookup_locked_at'));
    }
};
