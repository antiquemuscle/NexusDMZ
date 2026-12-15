<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NexusLMS intent/37 R5–R7 (user, 2026-12-15): the certificate's details
 * (course, instructor of record, EAN, fingerprints) and its redacted copy,
 * which NexusLMS delivers after the notice. Only the redacted copy is ever
 * here; the official one stays in NexusLMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $t) {
            $t->unsignedInteger('version')->nullable();
            $t->string('certificate_name')->nullable();
            $t->string('course_code', 120)->nullable();
            $t->string('course_title')->nullable();
            $t->date('completed_on')->nullable();
            $t->jsonb('instructor')->nullable();
            $t->string('ean', 64)->nullable()->index();
            $t->char('official_sha256', 64)->nullable();
            $t->char('redacted_sha256', 64)->nullable();
            $t->unsignedBigInteger('redacted_size')->nullable();
            $t->jsonb('fields_redacted')->nullable();
            $t->string('file_path')->nullable();
            $t->unsignedInteger('file_version')->nullable();
            $t->timestamp('file_received_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('certificates', fn (Blueprint $t) => $t->dropColumn([
            'version', 'certificate_name', 'course_code', 'course_title', 'completed_on', 'instructor', 'ean',
            'official_sha256', 'redacted_sha256', 'redacted_size', 'fields_redacted', 'file_path', 'file_version', 'file_received_at',
        ]));
    }
};
