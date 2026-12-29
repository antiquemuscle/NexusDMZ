<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * User 2026-12-29: instructors carry a second licence, the LTC instructor
 * number, beside the PSB one (licence_no). Accounts come from the Kiosk
 * dashboard in the digital governance suite through the provisioning API,
 * with its own key; external_ref is the suite's id for the person.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('instructors', function (Blueprint $t) {
            $t->string('ltc_licence_no', 40)->nullable()->after('licence_no');
            $t->string('external_ref', 80)->nullable()->unique()->after('uid');
            $t->string('source', 20)->nullable()->after('external_ref'); // governance | null (added here)
        });
        Schema::table('field_results', function (Blueprint $t) {
            $t->string('instructor_ltc_licence', 40)->nullable()->after('instructor_licence');
        });
        Schema::create('provisioning_keys', function (Blueprint $t) {
            $t->id();
            $t->string('prefix', 20)->unique();
            $t->string('hashed', 64)->unique(); // SHA-256 of the token, shown once
            $t->string('label')->nullable();
            $t->timestamp('revoked_at')->nullable();
            $t->timestamp('last_used_at')->nullable();
            $t->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('provisioning_keys');
        Schema::table('field_results', fn (Blueprint $t) => $t->dropColumn('instructor_ltc_licence'));
        Schema::table('instructors', function (Blueprint $t) {
            $t->dropUnique(['external_ref']);
            $t->dropColumn(['ltc_licence_no', 'external_ref', 'source']);
        });
    }
};
