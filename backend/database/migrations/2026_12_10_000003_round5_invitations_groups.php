<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Round 5 (NexusLMS intent/32 decisions 92-103, user 2026-12-10).
 *
 * - groups: NexusLMS group status (sharing, active or removed, managers)
 *   and where the company link came from: NexusLMS, or the Sun (decision
 *   94: company links are made downstream of NexusLMS).
 * - group_seats: each group's seats per course as NexusLMS counts them
 *   (decision 93: total, used, remaining).
 * - enrollments.lms_group_id: the NexusLMS group an enrollment came with.
 * - invitations: written by a LEXaiNOVA console, waiting for the student's
 *   onboarding (decisions 97-103). The invitation ID is the EAN (98).
 *   On a satellite, pending_handup marks a local change the Sun has not
 *   yet sent back; on the Sun, seq orders the changes it pushes down.
 * - consoles.invites / access_rules.invitations: the DMZ administrator
 *   designates which consoles may write invitations; the console's rule
 *   names which of its users may (decision 83).
 * - enrollment_requests.invitation_uid: an order made from an invitation.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('groups', function (Blueprint $t) {
            $t->string('sharing', 20)->nullable();
            $t->string('status', 20)->default('active');
            $t->unsignedInteger('managers')->nullable();
            $t->string('company_source', 10)->default('lms'); // lms | dmz
        });

        Schema::create('group_seats', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('group_id')->constrained()->cascadeOnDelete();
            $t->unsignedBigInteger('lms_course_id');
            $t->string('course_code')->nullable();
            $t->string('course_title')->nullable();
            $t->integer('total')->default(0);
            $t->integer('used')->default(0);
            $t->integer('remaining')->default(0);
            $t->timestamp('counted_at')->nullable();
            $t->timestamps();
            $t->unique(['group_id', 'lms_course_id']);
        });

        Schema::table('enrollments', fn (Blueprint $t) => $t->unsignedBigInteger('lms_group_id')->nullable());

        Schema::create('invitations', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 120)->unique(); // = the EAN
            $t->string('console', 100)->nullable();
            $t->string('origin', 100)->nullable(); // the satellite it was written at
            $t->string('company_id', 64);
            $t->string('email');
            $t->string('first_name')->nullable();
            $t->string('last_name')->nullable();
            $t->jsonb('lines');
            $t->jsonb('school_uids');
            $t->jsonb('values')->nullable();
            $t->string('status', 20)->default('waiting');
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('opened_at')->nullable();
            $t->unsignedSmallInteger('failed_checks')->default(0);
            $t->timestamp('locked_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->string('revoked_by')->nullable();
            $t->text('revoke_reason')->nullable();
            $t->string('receipt', 60)->nullable();
            $t->string('dmz_id', 30)->nullable()->index();
            $t->string('created_by')->nullable();
            $t->timestamp('state_at', 6);
            $t->boolean('pending_handup')->default(false)->index();
            $t->unsignedBigInteger('seq')->nullable()->index();
            $t->timestamps();
            $t->index(['company_id', 'status']);
        });

        Schema::table('consoles', fn (Blueprint $t) => $t->boolean('invites')->default(false));
        Schema::table('access_rules', fn (Blueprint $t) => $t->boolean('invitations')->default(false));
        Schema::table('enrollment_requests', fn (Blueprint $t) => $t->string('invitation_uid', 120)->nullable()->index());
        Schema::table('inbound_requests', fn (Blueprint $t) => $t->string('invitation_uid', 120)->nullable()->index());
    }

    public function down(): void
    {
        Schema::table('inbound_requests', fn (Blueprint $t) => $t->dropColumn('invitation_uid'));
        Schema::table('enrollment_requests', fn (Blueprint $t) => $t->dropColumn('invitation_uid'));
        Schema::table('access_rules', fn (Blueprint $t) => $t->dropColumn('invitations'));
        Schema::table('consoles', fn (Blueprint $t) => $t->dropColumn('invites'));
        Schema::dropIfExists('invitations');
        Schema::table('enrollments', fn (Blueprint $t) => $t->dropColumn('lms_group_id'));
        Schema::dropIfExists('group_seats');
        Schema::table('groups', fn (Blueprint $t) => $t->dropColumn(['sharing', 'status', 'managers', 'company_source']));
    }
};
