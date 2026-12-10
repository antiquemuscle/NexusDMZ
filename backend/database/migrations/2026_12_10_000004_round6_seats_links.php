<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Round 6 (intent/32 decisions 81-91, 104-110):
 *
 * - seats: every NexusLMS seat by its permanent ID, as NexusLMS reports it
 *   (seat.changed), plus seats a console issued here that NexusLMS has not
 *   applied yet (status pending, never counted twice: decision 87).
 * - group_seats.owed: seats a group owes for held enrollments.
 * - Console requests (seats issued or revoked) travel as enrollment
 *   requests with a console instead of a platform; a request written on
 *   the Sun itself has no satellite.
 * - company_links: LEXaiNOVA links companies to students or groups
 *   (decision 106), synced like invitations.
 * - invitations.parts: optional named parts (decision 108); an invitation
 *   line may also name a NexusLMS group and a seat (decision 88).
 * - consoles.seats/links and access_rules.seats/links: the DMZ
 *   administrator designates consoles, the console its users (83).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('seats', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // seat_<ulid>
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lms_group_id');
            $t->unsignedBigInteger('lms_course_id');
            $t->string('course_code')->nullable();
            $t->string('status', 20); // pending, available, used, owed, filled, revoked, refused
            $t->string('pending_action', 10)->nullable(); // issue, revoke: sent to NexusLMS, not applied yet
            $t->string('source', 30)->nullable();
            $t->string('issued_from', 120)->nullable();
            $t->string('issued_by')->nullable();
            $t->string('order_id', 120)->nullable();
            $t->unsignedBigInteger('lms_enrollment_id')->nullable();
            $t->string('dmz_id', 30)->nullable();
            $t->timestamp('used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoked_by')->nullable();
            $t->text('reason')->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->string('receipt', 40)->nullable(); // the console request that issued or revoked it
            $t->text('refusal')->nullable();
            $t->timestamp('changed_at', 6)->nullable(); // NexusLMS's time for the state held
            $t->timestamps();
            $t->index(['school_id', 'lms_group_id', 'lms_course_id']);
        });

        Schema::table('group_seats', fn (Blueprint $t) => $t->integer('owed')->default(0));

        Schema::table('enrollment_requests', function (Blueprint $t) {
            $t->foreignId('console_id')->nullable()->constrained()->nullOnDelete();
            $t->string('requested_by')->nullable();
            $t->string('kind', 20)->default('enrollment'); // enrollment, seats
        });
        DB::statement('alter table enrollment_requests alter column platform_id drop not null');
        DB::statement('alter table inbound_requests alter column satellite_id drop not null');

        Schema::create('company_links', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // lnk_<ulid>
            $t->string('kind', 10); // group, student
            $t->foreignId('school_id')->nullable()->constrained()->nullOnDelete();
            $t->unsignedBigInteger('lms_group_id')->nullable();
            $t->string('dmz_id', 30)->nullable();
            $t->string('company_id', 64);
            $t->string('status', 10)->default('active'); // active, removed
            $t->string('console')->nullable();
            $t->string('origin')->nullable();
            $t->string('created_by')->nullable();
            $t->text('note')->nullable();
            $t->string('removed_by')->nullable();
            $t->text('removed_reason')->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamp('state_at', 6);
            $t->boolean('pending_handup')->default(false);
            $t->bigInteger('seq')->default(0);
            $t->timestamps();
            $t->index(['dmz_id', 'status']);
            $t->index('seq');
        });

        // Decision 108: optional named parts an invitation carries for later rules.
        Schema::table('invitations', fn (Blueprint $t) => $t->jsonb('parts')->nullable());

        Schema::table('consoles', function (Blueprint $t) {
            $t->boolean('seats')->default(false);
            $t->boolean('links')->default(false);
        });
        Schema::table('access_rules', function (Blueprint $t) {
            $t->boolean('seats')->default(false);
            $t->boolean('links')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('access_rules', fn (Blueprint $t) => $t->dropColumn(['seats', 'links']));
        Schema::table('consoles', fn (Blueprint $t) => $t->dropColumn(['seats', 'links']));
        Schema::table('invitations', fn (Blueprint $t) => $t->dropColumn('parts'));
        Schema::dropIfExists('company_links');
        Schema::table('enrollment_requests', function (Blueprint $t) {
            $t->dropConstrainedForeignId('console_id');
            $t->dropColumn(['requested_by', 'kind']);
        });
        Schema::table('group_seats', fn (Blueprint $t) => $t->dropColumn('owed'));
        Schema::dropIfExists('seats');
    }
};
