<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Certificates and licenses (NexusLMS intent/34, user 2026-12-14). The
 * sharing agreement covers only what a company didn't pay for: a student's
 * own courses (no EAN) with their certificates, and their licenses. A
 * certificate follows its course's visibility; a license is shown to the
 * student's employers only when the student ticked it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('certificates', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->unsignedBigInteger('lms_certificate_id');
            $t->unsignedBigInteger('lms_enrollment_id')->nullable()->index();
            $t->string('number', 120)->nullable();
            $t->timestamp('issued_at')->nullable();
            $t->timestamp('expires_at')->nullable();
            $t->timestamp('cancelled_at')->nullable();
            $t->timestamp('changed_at')->nullable(); // the event time that set this state; older events change nothing
            $t->timestamps();
            $t->unique(['school_id', 'lms_certificate_id']);
        });
        Schema::create('licenses', function (Blueprint $t) {
            $t->id();
            $t->foreignId('school_id')->constrained()->cascadeOnDelete();
            $t->foreignId('person_id')->constrained('people')->cascadeOnDelete();
            $t->unsignedBigInteger('lms_license_id');
            $t->string('state', 10)->nullable();
            $t->string('number', 120)->nullable();
            $t->date('expires_on')->nullable();
            $t->boolean('is_home')->default(false);
            // The student's tick (never null: a license is only ever shared by consent).
            $t->boolean('shared')->default(false);
            $t->unsignedInteger('agreement_version')->nullable();
            // Always null: a license belongs to no company (lets ConsoleAccess treat it like a RETAIL record).
            $t->string('company_id', 64)->nullable();
            $t->timestamp('removed_at')->nullable();
            $t->timestamp('changed_at')->nullable();
            $t->timestamps();
            $t->unique(['school_id', 'lms_license_id']);
            $t->index('person_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('licenses');
        Schema::dropIfExists('certificates');
    }
};
