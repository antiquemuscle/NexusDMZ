<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NexusLMS intent/37 R7 (user, 2026-12-15): a certificate's redacted copy
 * is pushed from the Sun to the cluster satellites that serve its company,
 * so their consoles see it (consoles never call the Sun, decision 42).
 * - certificates.file_push_seq (Sun): its place in the push, set when the
 *   file arrives;
 * - satellites.certificate_file_cursor (Sun): how far each satellite got.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('certificates', function (Blueprint $t) {
            $t->unsignedBigInteger('file_push_seq')->nullable()->index();
        });
        Schema::table('satellites', function (Blueprint $t) {
            $t->unsignedBigInteger('certificate_file_cursor')->default(0);
        });
    }

    public function down(): void
    {
        Schema::table('satellites', fn (Blueprint $t) => $t->dropColumn('certificate_file_cursor'));
        Schema::table('certificates', fn (Blueprint $t) => $t->dropColumn('file_push_seq'));
    }
};
