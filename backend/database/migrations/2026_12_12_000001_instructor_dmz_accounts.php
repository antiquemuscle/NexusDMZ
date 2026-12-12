<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * The instructor DMZ, stage 1 (intent/36, user 2026-12-12): field
 * instructors (independent of any school), the client keys their kiosks and
 * portals use, and their API sessions. Also the eighth admin level, Field
 * instructor, and the two admin areas that manage them.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('instructors', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 40)->unique(); // ins_<ulid>, the ID other systems see
            $t->string('name');
            $t->string('email')->unique();
            $t->string('licence_no', 40)->nullable(); // TX DPS instructor licence, stamped on every result
            $t->string('type', 10); // internal | external (Hal Q1)
            $t->string('status', 12)->default('active'); // active | suspended
            $t->string('password')->nullable(); // chosen by the instructor from their setup link
            $t->text('totp_secret')->nullable(); // encrypted; set once the authenticator is confirmed
            $t->timestamp('totp_confirmed_at')->nullable();
            $t->unsignedBigInteger('totp_last_step')->nullable(); // a code is never accepted twice
            $t->string('setup_token_hash', 64)->nullable(); // one-use setup link (password + authenticator)
            $t->timestamp('setup_token_expires_at')->nullable();
            $t->unsignedSmallInteger('failed_attempts')->default(0);
            $t->timestamp('locked_until')->nullable();
            $t->timestamp('last_signed_in_at')->nullable();
            $t->rememberToken();
            $t->timestamps();
        });

        Schema::create('field_client_keys', function (Blueprint $t) {
            $t->id();
            $t->string('kind', 20); // aea_kiosk | web_portal | phone
            $t->string('prefix', 20)->unique();
            $t->string('hashed', 64)->unique(); // SHA-256 of the token, shown once
            $t->string('label')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });

        Schema::create('field_sessions', function (Blueprint $t) {
            $t->id();
            $t->foreignId('instructor_id')->constrained()->cascadeOnDelete();
            $t->foreignId('field_client_key_id')->constrained()->cascadeOnDelete();
            $t->string('prefix', 20);
            $t->string('hashed', 64)->unique();
            $t->timestamp('expires_at');
            $t->timestamp('last_seen_at');
            $t->timestamp('ended_at')->nullable();
            $t->string('ip', 45)->nullable();
            $t->timestamps();
            $t->index(['instructor_id', 'ended_at']);
        });

        // The eighth level (user, 2026-12-11: "this adds one more level to the DMZ
        // levels"). Field instructors sign in to the instructor DMZ only and see only
        // their own claims; what they may do is fixed there, so the level holds no
        // admin tasks.
        $seq = (int) DB::selectOne("select nextval('dmz_change_seq') as v")->v;
        if (! DB::table('levels')->where('code', 'FIELD')->exists()) {
            // After Auxiliary Instructor, before Ops and Executive (ranks only order the list).
            DB::table('levels')->where('rank', '>=', 6)->update(['rank' => DB::raw('rank + 1'), 'seq' => $seq]);
            DB::table('levels')->insert(['code' => 'FIELD', 'name' => 'Field Instructor', 'persona' => 'Independent field instructors (subcontractors), on the instructor DMZ only',
                'domain' => 'AUX_INSTRUCTOR', 'rank' => 6, 'scope' => 'Own claimed enrollments only; nothing beyond the enrollment', 'read_only' => true,
                'tasks' => json_encode([]), 'seq' => $seq, 'created_at' => now(), 'updated_at' => now()]);
        }
        // OPS and EXEC manage instructors and client keys on the instructor DMZ.
        foreach (DB::table('levels')->whereIn('code', ['OPS', 'EXEC'])->get() as $l) {
            $tasks = array_values(array_unique(array_merge(json_decode($l->tasks, true) ?? [], ['field.instructors', 'field.instructors.change', 'field.clients', 'field.clients.change'])));
            DB::table('levels')->where('id', $l->id)->update(['tasks' => json_encode($tasks), 'seq' => $seq]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('field_sessions');
        Schema::dropIfExists('field_client_keys');
        Schema::dropIfExists('instructors');
        DB::table('levels')->where('code', 'FIELD')->delete();
    }
};
