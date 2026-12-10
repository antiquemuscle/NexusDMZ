<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Heartbeat (user, 2026-12-10): the Sun pings each satellite every 15
 * seconds and counts the beats; thresholds set on the Sun say how many
 * missed beats are allowed before an alert and before a critical alert.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('satellites', function (Blueprint $t) {
            $t->timestamp('heartbeat_at')->nullable();      // last beat answered
            $t->timestamp('heartbeat_tried_at')->nullable(); // last beat sent
            $t->unsignedInteger('missed_beats')->default(0); // in a row
            $t->unsignedBigInteger('beats_ok')->default(0);
            $t->unsignedBigInteger('beats_missed')->default(0);
            $t->text('last_beat_error')->nullable();
            $t->unsignedInteger('heartbeat_warning')->nullable();  // this satellite's own threshold (null: the Sun's)
            $t->unsignedInteger('heartbeat_critical')->nullable();
        });
    }

    public function down(): void
    {
        Schema::table('satellites', fn (Blueprint $t) => $t->dropColumn(['heartbeat_at', 'heartbeat_tried_at', 'missed_beats', 'beats_ok', 'beats_missed', 'last_beat_error', 'heartbeat_warning', 'heartbeat_critical']));
    }
};
