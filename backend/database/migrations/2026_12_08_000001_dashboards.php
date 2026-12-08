<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Dashboards (user, 2026-12-08): admin roles (manager / read-only auditor),
 * a record of every report export, and a record of who opened a student's record.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $t) {
            $t->string('role', 20)->default('manager'); // manager | auditor (read-only)
        });

        Schema::create('exports', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('actor');
            $t->string('report', 40);
            $t->jsonb('filters');
            $t->unsignedInteger('rows');
            $t->string('sha256', 64);
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at');
        });

        // Kept by DMZ ID, not a foreign key: a purge removes the person, never the record of who looked.
        Schema::create('record_views', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained()->nullOnDelete();
            $t->string('actor');
            $t->string('dmz_id', 30);
            $t->string('ip', 45)->nullable();
            $t->timestamp('viewed_at');
            $t->index(['dmz_id', 'viewed_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('record_views');
        Schema::dropIfExists('exports');
        Schema::table('users', fn (Blueprint $t) => $t->dropColumn('role'));
    }
};
