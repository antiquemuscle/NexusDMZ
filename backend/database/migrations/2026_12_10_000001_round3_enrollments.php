<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 3 (NexusLMS intent/32 decisions 52-80; build plan stages 1-7, 9):
 * the DMZ cluster as a distributed database.
 *
 * - catalogs: each school's catalog (published courses and packages,
 *   profile field definitions, groups with company IDs) as NexusLMS sent it;
 *   kept on the Sun and pushed to satellites (stage 1).
 * - platforms / platform_keys: enrollment platforms on a satellite (the
 *   onboarding site, a WooCommerce site), each key limited to a list of
 *   schools (stage 2, decision 66). Keys are stored hashed.
 * - enrollment_requests: on a satellite, what a platform sent, with its
 *   receipt. Sensitive values are held encrypted only until the Sun
 *   collects the request (decision 64); results come back down (stage 5).
 * - inbound_requests / inbox: on the Sun, requests collected from
 *   satellites, split per school for NexusLMS to fetch (stages 3-4).
 * - reports / report_events: the reporting channel (stage 7, decisions
 *   68-75), with its audit trail.
 * - profile_values: on the Sun, students' profile values, sensitive ones
 *   encrypted (stage 6).
 * - settings: Sun-wide settings, such as the never-change field keys
 *   (decision 72).
 * - dmz_change_seq: one sequence ordering changes the Sun pushes down
 *   (inbound requests, reports), each satellite keeping its position.
 */
return new class extends Migration
{
    public function up(): void
    {
        DB::statement('CREATE SEQUENCE IF NOT EXISTS dmz_change_seq');

        Schema::create('catalogs', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->unique()->constrained()->cascadeOnDelete();
            $t->jsonb('data');
            $t->string('hash', 64);
            $t->timestamp('received_at');
            $t->timestamps();
        });

        Schema::create('platforms', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();
            $t->jsonb('school_uids'); // the schools its keys may enroll into
            $t->string('status', 20)->default('active');
            $t->timestamps();
        });

        Schema::create('platform_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('platform_id')->constrained()->cascadeOnDelete();
            $t->string('prefix', 16)->unique(); // shown, to tell keys apart
            $t->string('hashed', 64)->unique(); // sha256 of the whole token
            $t->string('label')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });

        Schema::create('enrollment_requests', function (Blueprint $t) {
            $t->id();
            $t->string('receipt', 40)->unique(); // enr_<ulid>
            $t->foreignId('platform_id')->constrained()->cascadeOnDelete();
            $t->string('idempotency_key', 120);
            $t->string('body_hash', 64);
            $t->string('order_id', 120);
            $t->string('source', 40)->nullable();
            $t->jsonb('purchaser')->nullable();
            $t->string('status', 20)->default('received'); // received, collected, at_school, completed, partial, refused
            $t->jsonb('lines');      // every line without sensitive values, with its school uid and index
            $t->text('sensitive')->nullable(); // encrypted {index: {key: value}}, deleted once collected
            $t->jsonb('results');    // per line: accepted / refused (with code) / the school's result
            $t->timestamp('collected_at')->nullable();
            $t->timestamp('at_school_at')->nullable();
            $t->timestamp('completed_at')->nullable();
            $t->timestamps();
            $t->unique(['platform_id', 'idempotency_key']);
            $t->index('status');
        });

        Schema::create('inbound_requests', function (Blueprint $t) {
            $t->id();
            $t->foreignId('satellite_id')->constrained()->cascadeOnDelete();
            $t->string('receipt', 40);
            $t->string('order_id', 120);
            $t->string('source', 40)->nullable();
            $t->string('platform', 100)->nullable();
            $t->jsonb('refused'); // lines the satellite refused, for reports
            $t->bigInteger('seq');
            $t->timestamps();
            $t->unique(['satellite_id', 'receipt']);
            $t->index(['satellite_id', 'seq']);
        });

        Schema::create('inbox', function (Blueprint $t) {
            $t->id();
            $t->string('ref', 30)->unique(); // inb_<ulid>, NexusLMS's idempotency key
            $t->foreignId('inbound_request_id')->constrained()->cascadeOnDelete();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->jsonb('payload');    // the school's lines (original indexes), purchaser, order id
            $t->text('sensitive')->nullable(); // encrypted, deleted once NexusLMS has the request
            $t->string('status', 20)->default('waiting'); // waiting, at_school, done
            $t->jsonb('result')->nullable();
            $t->timestamp('fetched_at')->nullable();
            $t->timestamp('done_at')->nullable();
            $t->timestamps();
            $t->index(['school_id', 'status']);
        });

        Schema::create('reports', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 30)->unique(); // rpt_<ulid>, the same on the Sun and every satellite
            $t->string('kind', 40); // never_change_mismatch, refused_enrollment, possible_duplicate, skipped_value
            $t->foreignId('school_id')->nullable()->constrained()->nullOnDelete();
            $t->string('dmz_id', 30)->nullable();
            $t->unsignedBigInteger('lms_user_id')->nullable();
            $t->string('company_id', 64)->nullable();
            $t->string('summary', 500);
            $t->jsonb('details');
            $t->string('status', 20)->default('open'); // open, resolved
            $t->text('resolution')->nullable();
            $t->string('resolved_by')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->bigInteger('seq')->default(0);
            $t->timestamps();
            $t->index(['status', 'kind']);
            $t->index('seq');
        });

        Schema::create('report_events', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 30)->unique(); // rev_<ulid>: travels with the report
            $t->foreignId('report_id')->constrained()->cascadeOnDelete();
            $t->string('action', 20); // raised, viewed, noted, resolved
            $t->string('by')->nullable();
            $t->text('note')->nullable();
            $t->timestamp('at');
            $t->timestamp('sent_at')->nullable(); // on a satellite: handed to the Sun
            $t->timestamps();
        });

        Schema::create('profile_values', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lms_user_id');
            $t->string('dmz_id', 30)->nullable();
            $t->string('key', 64);
            $t->text('value')->nullable(); // encrypted when sensitive
            $t->boolean('sensitive')->default(false);
            $t->timestamps();
            $t->unique(['school_id', 'lms_user_id', 'key']);
            $t->index('dmz_id');
        });

        Schema::create('settings', function (Blueprint $t) {
            $t->string('key', 64)->primary();
            $t->jsonb('value');
            $t->timestamps();
        });

        Schema::table('satellites', function (Blueprint $t) {
            $t->bigInteger('change_cursor')->default(0);
            $t->jsonb('catalog_hashes')->nullable();
            $t->unsignedInteger('push_seconds')->default(60);
            $t->jsonb('company_ids')->nullable(); // null: every company (stage 9)
        });

        Schema::table('schools', function (Blueprint $t) {
            $t->unsignedInteger('cycle_seconds')->nullable(); // NexusLMS's cycle, as it reports it
            $t->timestamp('last_cycle_at')->nullable();
            $t->jsonb('cycles')->nullable(); // on a satellite: {push_seconds, school_seconds} from the Sun
        });

        Schema::table('access_rules', function (Blueprint $t) {
            $t->boolean('see_reports')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('access_rules', fn (Blueprint $t) => $t->dropColumn('see_reports'));
        Schema::table('schools', fn (Blueprint $t) => $t->dropColumn(['cycle_seconds', 'last_cycle_at', 'cycles']));
        Schema::table('satellites', fn (Blueprint $t) => $t->dropColumn(['change_cursor', 'catalog_hashes', 'push_seconds', 'company_ids']));
        foreach (['settings', 'profile_values', 'report_events', 'reports', 'inbox', 'inbound_requests', 'enrollment_requests', 'platform_keys', 'platforms', 'catalogs'] as $table) {
            Schema::dropIfExists($table);
        }
        DB::statement('DROP SEQUENCE IF EXISTS dmz_change_seq');
    }
};
