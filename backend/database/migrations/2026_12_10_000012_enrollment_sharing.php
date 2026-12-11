<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The student's consent on each course (NexusLMS intent/34 stage 5): null
 * means the school does not ask (the earlier rules apply); false hides the
 * course from other companies, true shows it to the student's employers.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $t) {
            $t->boolean('shared')->nullable();
            $t->timestamp('shared_at')->nullable();
            $t->unsignedInteger('agreement_version')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('enrollments', fn (Blueprint $t) => $t->dropColumn(['shared', 'shared_at', 'agreement_version']));
    }
};
