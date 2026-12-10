<?php

use App\Models\Invitation;
use App\Services\Seats;
use App\Support\Seq;
use Illuminate\Database\Migrations\Migration;

/**
 * Invitations written on the Sun waited for a hand-up there is no Sun to
 * take, so they never reached the satellites: give each its place in the
 * push (round 6 live test, 2026-12-10).
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Seats::isSun()) {
            return;
        }
        Invitation::where('pending_handup', true)->orderBy('id')->each(
            fn (Invitation $i) => Invitation::whereKey($i->id)->update(['pending_handup' => false, 'seq' => Seq::next()])
        );
    }

    public function down(): void {}
};
