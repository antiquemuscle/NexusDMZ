<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The percentage NexusLMS shows the student (user, 2026-12-20: by lesson
 * play time, or by steps where a course is set to it). The step counts are
 * still kept beside it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', fn (Blueprint $t) => $t->unsignedSmallInteger('progress_pct')->nullable());
    }

    public function down(): void
    {
        Schema::table('enrollments', fn (Blueprint $t) => $t->dropColumn('progress_pct'));
    }
};
