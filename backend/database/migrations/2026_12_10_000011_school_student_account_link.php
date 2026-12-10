<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/** A login's linked account across conjoined NexusLMS schools (intent/34 stage 3). */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('school_students', function (Blueprint $t) {
            $t->string('account_link', 26)->nullable()->index();
        });
    }

    public function down(): void
    {
        Schema::table('school_students', fn (Blueprint $t) => $t->dropColumn('account_link'));
    }
};
