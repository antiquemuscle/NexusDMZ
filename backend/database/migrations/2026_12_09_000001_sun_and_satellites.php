<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/*
 * The planetary model, first slice (intent/32 decisions 39-51): a Sun DMZ
 * takes the schools' data and pushes it on to satellite DMZs; consoles read
 * satellites, never the Sun. Satellites never call the Sun.
 *
 * - satellites (on the Sun): where to push, with the key the satellite
 *   issued, which schools go (null = every school) and how far it has got.
 * - sun_keys (on a satellite): the key the Sun signs its pushes with.
 * - feed.event_id: the event a feed row came from, so the push can send the
 *   school's original event (with its NexusLMS ids) to the satellite.
 * - schools.via_sun: on a satellite, a school that arrives from the Sun.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('satellites', function (Blueprint $t) {
            $t->id();
            $t->string('name', 100)->unique();
            $t->string('url');
            $t->string('key_id', 40);
            $t->text('secret'); // encrypted
            $t->jsonb('school_uids')->nullable(); // null = every school
            $t->unsignedBigInteger('feed_cursor')->default(0);
            $t->unsignedBigInteger('question_cursor')->default(0);
            $t->string('status', 20)->default('active'); // active | paused
            $t->timestamp('last_push_at')->nullable();
            $t->timestamp('last_ok_at')->nullable();
            $t->text('last_error')->nullable();
            $t->timestamps();
        });

        Schema::create('sun_keys', function (Blueprint $t) {
            $t->id();
            $t->string('key_id', 40)->unique();
            $t->text('secret'); // encrypted
            $t->string('label')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamps();
        });

        Schema::table('feed', function (Blueprint $t) {
            $t->unsignedBigInteger('event_id')->nullable();
        });

        Schema::table('schools', function (Blueprint $t) {
            $t->boolean('via_sun')->default(false);
        });
    }

    public function down(): void
    {
        Schema::table('schools', fn (Blueprint $t) => $t->dropColumn('via_sun'));
        Schema::table('feed', fn (Blueprint $t) => $t->dropColumn('event_id'));
        Schema::dropIfExists('sun_keys');
        Schema::dropIfExists('satellites');
    }
};
