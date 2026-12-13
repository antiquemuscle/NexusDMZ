<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Practical records for consoles, and the field timeline (user, 2026-12-13).
 *
 * - field_results (instructor DMZ): the kiosk's own activity list, and the
 *   field session and app that sent the result.
 * - practical_up.push_seq (Sun): a result's position in the stream pushed
 *   down to cluster satellites, taken again when NexusLMS answers it.
 * - satellites.practical_result_cursor (Sun): how far each cluster
 *   satellite has received that stream.
 * - practical_records + practical_record_files (cluster satellites): the
 *   results and their files (the TR-001 PDF) a LEXaiNOVA console may
 *   request (intent/32 decision 42: consoles never call the Sun).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('field_results', function (Blueprint $t) {
            $t->jsonb('activity')->nullable(); // the kiosk's timestamped events (instructor.md "activity")
            $t->foreignId('field_session_id')->nullable()->constrained()->nullOnDelete();
            $t->string('client_kind', 20)->nullable(); // aea_kiosk | web_portal | phone
        });
        Schema::table('practical_up', function (Blueprint $t) {
            $t->unsignedBigInteger('push_seq')->nullable()->index();
        });
        Schema::table('satellites', function (Blueprint $t) {
            $t->unsignedBigInteger('practical_result_cursor')->default(0);
        });
        Schema::create('practical_records', function (Blueprint $t) {
            $t->id();
            $t->uuid('uid')->unique(); // the field result_id
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lms_enrollment_id');
            $t->unsignedBigInteger('lesson_id');
            $t->string('grade', 16);
            $t->boolean('safety_dismissal')->default(false);
            $t->timestamp('assessed_at')->nullable();
            $t->string('status', 20)->nullable(); // NexusLMS's answer: recorded | awaiting_approval | refused
            $t->string('outcome', 16)->nullable();
            $t->jsonb('data'); // course, lesson, kind, values, items_missing, mismatches, instructor, timeline, answer
            $t->timestamps();
            $t->index(['school_id', 'lms_enrollment_id']);
        });
        Schema::create('practical_record_files', function (Blueprint $t) {
            $t->id();
            $t->foreignId('practical_record_id')->constrained()->cascadeOnDelete();
            $t->string('file_id', 40);
            $t->string('document_type', 60);
            $t->string('filename');
            $t->string('content_type', 60);
            $t->unsignedBigInteger('size');
            $t->string('sha256', 64);
            $t->string('path')->nullable(); // null: held at the Sun only (too large to push)
            $t->timestamps();
            $t->unique(['practical_record_id', 'file_id']);
        });

        // Results already at the Sun with their files go down on the next push.
        if (Schema::hasTable('practical_up')) {
            foreach (DB::table('practical_up')->where('kind', 'result')->where('files_complete', true)->whereNull('push_seq')
                ->where(fn ($q) => $q->whereNull('answer')->orWhereRaw("answer->>'status' <> 'refused'"))->orderBy('id')->pluck('id') as $id) {
                DB::table('practical_up')->where('id', $id)->update(['push_seq' => (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v]);
            }
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('practical_record_files');
        Schema::dropIfExists('practical_records');
        Schema::table('satellites', fn (Blueprint $t) => $t->dropColumn('practical_result_cursor'));
        Schema::table('practical_up', fn (Blueprint $t) => $t->dropColumn('push_seq'));
        Schema::table('field_results', function (Blueprint $t) {
            $t->dropConstrainedForeignId('field_session_id');
            $t->dropColumn(['activity', 'client_kind']);
        });
    }
};
