<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Instructor DMZ stage 6 (intent/36 decisions 17-22; intent/32 decisions 52,
 * 121-125): results and class notices go up to the Sun on the answers to its
 * pushes, files by notice then request; NexusLMS collects them from the Sun,
 * and its answer rides back down on the Sun's next push.
 */
return new class extends Migration
{
    public function up(): void
    {
        // On the instructor DMZ.
        Schema::table('field_outbox', function (Blueprint $t) {
            $t->string('uid', 40)->nullable()->unique(); // up_<ulid>
            $t->foreignId('field_result_id')->nullable()->constrained()->nullOnDelete();
        });
        Schema::table('field_files', function (Blueprint $t) {
            $t->timestamp('sun_confirmed_at')->nullable(); // the Sun has it; our copy is deleted
        });

        // On the Sun.
        Schema::create('practical_up', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique();
            $t->foreignId('satellite_id')->constrained()->cascadeOnDelete(); // the instructor DMZ it came from
            $t->string('kind', 20); // result | class_set | class_cancelled
            $t->string('school_uid', 26);
            $t->unsignedBigInteger('lms_enrollment_id');
            $t->jsonb('payload');
            $t->boolean('files_complete')->default(false);
            $t->timestamp('files_tried_at')->nullable();
            $t->timestamp('acked_at')->nullable();      // ack sent down to the instructor DMZ
            $t->timestamp('delivered_at')->nullable();  // NexusLMS took it
            $t->jsonb('answer')->nullable();            // NexusLMS's answer on a result
            $t->timestamp('answered_at')->nullable();
            $t->timestamp('answer_sent_at')->nullable(); // carried down to the instructor DMZ
            $t->timestamps();
            $t->index(['school_uid', 'delivered_at']);
        });
        Schema::create('practical_files', function (Blueprint $t) {
            $t->id();
            $t->string('file_id', 40)->unique();
            $t->foreignId('practical_up_id')->constrained('practical_up')->cascadeOnDelete();
            $t->string('document_type', 60);
            $t->string('filename');
            $t->string('content_type', 60);
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64)->index();
            $t->string('path')->nullable();
            $t->timestamp('fetched_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('practical_files');
        Schema::dropIfExists('practical_up');
        Schema::table('field_files', fn (Blueprint $t) => $t->dropColumn('sun_confirmed_at'));
        Schema::table('field_outbox', function (Blueprint $t) {
            $t->dropConstrainedForeignId('field_result_id');
            $t->dropColumn('uid');
        });
    }
};
