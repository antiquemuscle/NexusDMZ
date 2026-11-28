<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * NexusDMZ's core (NexusLMS intent/32, round 1, user 2026-11-28): only what
 * the design has decided.
 *
 * - schools + school_keys: the NexusLMS schools that send here, keyed by
 *   the school's permanent uid; a school may hold two live keys at once so
 *   a key can be rotated without downtime. Secrets are stored encrypted
 *   (HMAC needs the secret itself, so a one-way hash can't work).
 * - people + person_contacts: the DMZ's students (decision 21: the DMZ
 *   issues the student ID); contacts normalized for the matching rules
 *   (decision 32).
 * - school_students: a NexusLMS login in a school, linked to a person,
 *   with the possible-duplicate flag (decisions 22-24).
 * - companies, groups, group_memberships: companies tied to groups
 *   (decisions 16, 35); membership history with dates.
 * - enrollments + enrollment_history: copies of NexusLMS's enrollments.
 * - questions + question_versions: each school's bank by serial and
 *   version (decisions 8, 9, 18).
 * - answers: asked, correct and time per question (decision 10).
 * - events: everything received, append-only, once per school and source
 *   event (idempotent). Monthly partitioning comes when the volume needs it.
 * - permissions: an independent student's grant to a company (decision 17).
 * - consoles, console_keys, console_scopes: tables only for now (the
 *   console API is a later round).
 * - audit_log: actions taken in the DMZ itself (admins, purges, keys).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('schools', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 26)->unique();
            $t->string('name');
            $t->string('status', 20)->default('active'); // active | suspended
            $t->timestamp('last_event_at')->nullable();
            $t->timestamps();
        });

        Schema::create('school_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->string('key_id', 40)->unique();
            $t->text('secret'); // encrypted
            $t->string('label')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });

        Schema::create('people', function (Blueprint $t) {
            $t->id();
            $t->string('dmz_id', 30)->unique(); // dmz_<ulid>
            $t->string('first_name');
            $t->string('last_name');
            $t->string('first_key'); // normalized for matching
            $t->string('last_key');
            $t->timestamps();
            $t->index(['last_key', 'first_key']);
        });

        Schema::create('person_contacts', function (Blueprint $t) {
            $t->id();
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->string('kind', 10); // email | phone
            $t->string('value'); // normalized: lower-case email, phone digits with country code
            $t->timestamps();
            $t->unique(['person_id', 'kind', 'value']);
            $t->index(['kind', 'value']);
        });

        Schema::create('school_students', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lms_user_id');
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->string('match', 10); // new | known
            $t->timestamp('possible_duplicate_at')->nullable();
            $t->string('duplicate_resolution', 20)->nullable(); // same_person | different_person
            $t->timestamps();
            $t->unique(['school_id', 'lms_user_id']);
        });

        Schema::create('companies', function (Blueprint $t) {
            $t->id();
            $t->string('company_id', 64)->unique();
            $t->string('name');
            $t->timestamps();
        });

        Schema::create('groups', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lms_group_id');
            $t->string('name');
            $t->string('company_id', 64)->nullable();
            $t->timestamps();
            $t->unique(['school_id', 'lms_group_id']);
        });

        Schema::create('group_memberships', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->foreignId('group_id')->constrained()->cascadeOnDelete();
            $t->timestamp('joined_at');
            $t->timestamp('left_at')->nullable();
            $t->timestamps();
            $t->index(['person_id', 'left_at']);
        });

        Schema::create('enrollments', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lms_enrollment_id');
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->unsignedBigInteger('lms_course_id');
            $t->string('course_code')->nullable();
            $t->string('course_title')->nullable();
            $t->string('company_id', 64)->nullable(); // its group's company at enrollment; null = independent
            $t->string('status', 30);
            $t->decimal('final_score', 5, 2)->nullable();
            $t->timestamp('enrolled_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('status_at')->nullable();
            $t->timestamps();
            $t->unique(['school_id', 'lms_enrollment_id']);
            $t->index(['person_id']);
        });

        Schema::create('enrollment_history', function (Blueprint $t) {
            $t->id();
            $t->foreignId('enrollment_id')->constrained()->cascadeOnDelete();
            $t->string('status', 30);
            $t->decimal('final_score', 5, 2)->nullable();
            $t->timestamp('at');
            $t->timestamps();
        });

        Schema::create('questions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->string('serial', 64);
            $t->unsignedInteger('current_version');
            $t->string('objective_code')->nullable();
            $t->string('concentration_code')->nullable();
            $t->timestamps();
            $t->unique(['school_id', 'serial']);
            $t->index('serial');
        });

        Schema::create('question_versions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('question_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('version');
            $t->jsonb('content'); // type, text, options, answer, translations, explanation
            $t->timestamps();
            $t->unique(['question_id', 'version']);
        });

        Schema::create('answers', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->unsignedBigInteger('lms_enrollment_id')->nullable();
            $t->string('serial', 64);
            $t->unsignedInteger('version');
            $t->boolean('correct');
            $t->unsignedInteger('seconds')->nullable();
            $t->string('kind', 20); // exam | practice | quiz
            $t->timestamp('answered_at');
            $t->timestamps();
            $t->index(['serial', 'version']);
            $t->index(['school_id', 'serial']);
            $t->index('person_id');
        });

        Schema::create('events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->string('source_event_id', 64);
            $t->string('type', 60);
            $t->string('format_version', 10);
            $t->string('dmz_id', 30)->nullable();
            $t->timestamp('occurred_at');
            $t->jsonb('payload');
            $t->timestamp('projected_at')->nullable();
            $t->string('projection_error')->nullable();
            $t->timestamps();
            $t->unique(['school_id', 'source_event_id']);
            $t->index(['type', 'occurred_at']);
            $t->index('dmz_id');
        });

        Schema::create('permissions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->string('company_id', 64);
            $t->timestamp('granted_at');
            $t->timestamp('withdrawn_at')->nullable();
            $t->timestamps();
            $t->index(['person_id', 'company_id']);
        });

        Schema::create('consoles', function (Blueprint $t) {
            $t->id();
            $t->string('name');
            $t->string('status', 20)->default('active');
            $t->timestamps();
        });

        Schema::create('console_keys', function (Blueprint $t) {
            $t->id();
            $t->foreignId('console_id')->constrained()->cascadeOnDelete();
            $t->string('key_id', 40)->unique();
            $t->text('secret'); // encrypted
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });

        Schema::create('console_scopes', function (Blueprint $t) {
            $t->id();
            $t->foreignId('console_id')->constrained()->cascadeOnDelete();
            $t->foreignId('school_id')->nullable()->constrained()->cascadeOnDelete();
            $t->string('company_id', 64)->nullable();
            $t->boolean('see_questions')->default(false);
            $t->timestamps();
        });

        Schema::create('audit_log', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->nullable()->constrained('users')->nullOnDelete();
            $t->string('actor')->nullable(); // "console command", a school key, …
            $t->string('action', 60);
            $t->string('subject')->nullable();
            $t->jsonb('details')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamp('created_at');
            $t->index('action');
        });
    }

    public function down(): void
    {
        foreach (['audit_log', 'console_scopes', 'console_keys', 'consoles', 'permissions', 'events', 'answers', 'question_versions', 'questions', 'enrollment_history', 'enrollments', 'group_memberships', 'groups', 'companies', 'school_students', 'person_contacts', 'people', 'school_keys', 'schools'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
