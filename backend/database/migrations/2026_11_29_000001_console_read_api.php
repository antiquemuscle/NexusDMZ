<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * The console read API (NexusLMS intent/32 decisions 12, 19, 28, 33; user
 * 2026-11-28; first console: LEXaiNOVA).
 *
 * - feed: what consoles read "since my last position". One row per change,
 *   written when an event is placed in the tables (and for registrations
 *   and purges), with the school and company resolved so each console only
 *   gets what its scopes allow. Positions are handed out under a lock, so
 *   a reader never skips a row that commits late.
 * - consoles.manages_access: the console may change the who-sees-what
 *   rules (decision 33: changed by its admin-level users).
 * - access_rules: who-sees-what per console user, held in the DMZ so a
 *   change applies the same way in every console (decision 33). Keyed by
 *   the console user's email.
 * - console_keys.label, like school keys.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('feed', function (Blueprint $t) {
            $t->id(); // the position
            $t->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete(); // null: not one school's (a purge)
            $t->string('type', 60);
            $t->string('dmz_id', 30)->nullable();
            $t->string('company_id', 64)->nullable(); // null on a student's records = independent
            $t->jsonb('data');
            $t->timestamp('occurred_at');
            $t->timestamp('created_at');
            $t->index('dmz_id');
        });

        Schema::table('consoles', function (Blueprint $t) {
            $t->boolean('manages_access')->default(false)->after('status');
            $t->timestamp('last_request_at')->nullable()->after('manages_access');
        });

        Schema::table('console_keys', function (Blueprint $t) {
            $t->string('label')->nullable()->after('secret');
        });

        Schema::create('access_rules', function (Blueprint $t) {
            $t->id();
            $t->string('user')->unique(); // the console user's email, lower-case
            $t->jsonb('companies')->nullable(); // null: everything the console has; a list: these companies, and independents who gave one of them permission
            $t->boolean('see_questions')->default(false);
            $t->foreignId('updated_by_console_id')->nullable()->constrained('consoles')->nullOnDelete();
            $t->string('updated_by_user')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('access_rules');
        Schema::table('console_keys', fn (Blueprint $t) => $t->dropColumn('label'));
        Schema::table('consoles', fn (Blueprint $t) => $t->dropColumn(['manages_access', 'last_request_at']));
        Schema::dropIfExists('feed');
    }
};
