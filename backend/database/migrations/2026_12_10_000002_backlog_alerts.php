<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Backlog alerts (user, 2026-12-09): an offline hop with something waiting
 * for it is a backlog event. Day 3 alert, day 7 critical alert, daily
 * reminders until answered; when it clears, reminders stop and the event is
 * archived. Every message (the system's and the admins' answers) is kept.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('alerts', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 30)->unique();
            $t->string('kind', 40);          // satellite_unreachable | school_not_cycling | sun_silent
            $t->string('subject_key', 80);   // e.g. satellite:3, school:7, sun
            $t->string('subject_name');
            $t->string('status', 12)->default('open'); // open | archived
            $t->string('level', 10)->nullable();       // warning | critical (null: watching, under day 3)
            $t->timestamp('offline_since');
            $t->jsonb('backlog')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamp('warned_at')->nullable();
            $t->timestamp('critical_at')->nullable();
            $t->timestamp('last_sent_at')->nullable();
            $t->timestamp('answered_at')->nullable();  // answered at the current level
            $t->string('answered_by')->nullable();
            $t->timestamp('cleared_at')->nullable();
            $t->timestamps();
            $t->index(['status', 'subject_key']);
        });
        Schema::create('alert_messages', function (Blueprint $t) {
            $t->id();
            $t->foreignId('alert_id')->constrained()->cascadeOnDelete();
            $t->string('type', 12);   // alert | critical | reminder | answer | cleared
            $t->string('by');         // "NexusDMZ" or the admin's email
            $t->text('body');
            $t->jsonb('emailed_to')->nullable();
            $t->timestamp('at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('alert_messages');
        Schema::dropIfExists('alerts');
    }
};
