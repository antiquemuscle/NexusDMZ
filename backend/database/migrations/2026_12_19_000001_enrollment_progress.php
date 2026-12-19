<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * How far a student is in each enrollment (user, 2026-12-19, for Command
 * Center): the course's top-level steps and how many are done, as
 * NexusLMS last reported. ean widens to 64 to match NexusLMS.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $t) {
            $t->unsignedInteger('steps_completed')->nullable();
            $t->unsignedInteger('steps_total')->nullable();
            $t->timestamp('progress_at')->nullable();
            $t->string('ean', 64)->nullable()->change();
        });
    }

    public function down(): void
    {
        Schema::table('enrollments', fn (Blueprint $t) => $t->dropColumn(['steps_completed', 'steps_total', 'progress_at']));
    }
};
