<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Henry's certificate-fields request (user 2026-12-26):
 * - the values NexusLMS releases for a Command Center certificate are kept
 *   encrypted, apart from the request's results, and deleted once the
 *   console reads them or five minutes after they arrive (released_end
 *   says which);
 * - a login's profile check from NexusLMS: flags only, never values.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollment_requests', function (Blueprint $t) {
            $t->text('released')->nullable();
            $t->timestamp('released_at')->nullable();
            $t->string('released_end', 20)->nullable(); // picked_up | expired
            $t->timestamp('released_end_at')->nullable();
        });
        Schema::table('inbox', function (Blueprint $t) {
            $t->text('released')->nullable();
            $t->timestamp('released_at')->nullable();
        });
        Schema::table('school_students', function (Blueprint $t) {
            $t->string('profile_qc_status', 20)->nullable(); // clean | needs_correction; null = not checked
            $t->jsonb('profile_qc_flags')->nullable();
            $t->jsonb('profile_qc_warnings')->nullable();
            $t->timestamp('profile_qc_at')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('enrollment_requests', fn (Blueprint $t) => $t->dropColumn(['released', 'released_at', 'released_end', 'released_end_at']));
        Schema::table('inbox', fn (Blueprint $t) => $t->dropColumn(['released', 'released_at']));
        Schema::table('school_students', fn (Blueprint $t) => $t->dropColumn(['profile_qc_status', 'profile_qc_flags', 'profile_qc_warnings', 'profile_qc_at']));
    }
};
