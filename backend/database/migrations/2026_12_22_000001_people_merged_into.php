<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * A duplicate resolved (2026-12-22): NexusLMS reports that this person's
 * logins were retired in favour of another person, by DMZ ID. Cleared
 * again if the resolution is rolled back.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('people', function (Blueprint $t) {
            $t->string('merged_into', 40)->nullable()->index();
            $t->timestamp('merged_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('people', function (Blueprint $t) {
            $t->dropColumn(['merged_into', 'merged_at']);
        });
    }
};
