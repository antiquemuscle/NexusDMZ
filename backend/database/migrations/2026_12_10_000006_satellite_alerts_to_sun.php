<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;

/**
 * Satellites pass their messages to the Sun; the Sun is the only one able to
 * report (user, 2026-12-10). A satellite's alert messages get an ID and are
 * handed up; the Sun keeps them, marked with the satellite they came from.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('alert_messages', function (Blueprint $t) {
            $t->string('uid', 30)->nullable()->unique();
            $t->timestamp('handed_up_at')->nullable();
        });
        Schema::table('alerts', function (Blueprint $t) {
            $t->string('origin')->nullable(); // on the Sun: the satellite an alert came from
        });
        foreach (DB::table('alert_messages')->whereNull('uid')->pluck('id') as $id) {
            DB::table('alert_messages')->where('id', $id)->update(['uid' => 'alm_'.strtolower((string) Str::ulid())]);
        }
    }

    public function down(): void
    {
        Schema::table('alerts', fn (Blueprint $t) => $t->dropColumn('origin'));
        Schema::table('alert_messages', fn (Blueprint $t) => $t->dropColumn(['uid', 'handed_up_at']));
    }
};
