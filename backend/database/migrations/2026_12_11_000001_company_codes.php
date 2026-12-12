<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Company codes (round 8, intent/32 decisions 115-120, user 2026-12-11):
 * the first 3 letters of an EAN are the company code, kept on every
 * enrollment; the Sun keeps which company_id a code stands for (more than
 * one code to a company). A mapped code lets the company see the
 * enrollments carrying it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $t) {
            $t->string('company_code', 3)->nullable()->index();
        });
        DB::statement("update enrollments set company_code = upper(substr(ean, 1, 3)) where ean ~* '^[a-z]{3}'");

        Schema::create('company_codes', function (Blueprint $t) {
            $t->id();
            $t->string('code', 3)->unique();
            $t->string('company_id', 64)->index();
            $t->text('note')->nullable();
            $t->string('set_by')->nullable();
            $t->string('console')->nullable();
            $t->timestamps();
        });

        // The new admin area: See for every level that sees enrollments, Change for those that change consoles.
        foreach (DB::table('levels')->get() as $level) {
            $tasks = json_decode($level->tasks ?? '[]', true) ?: [];
            if (in_array('sun.enrollments', $tasks, true) && ! in_array('sun.companies', $tasks, true)) {
                $tasks[] = 'sun.companies';
            }
            if (in_array('sun.consoles.change', $tasks, true) && ! in_array('sun.companies.change', $tasks, true)) {
                $tasks[] = 'sun.companies.change';
            }
            DB::table('levels')->where('id', $level->id)->update(['tasks' => json_encode(array_values($tasks))]);
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('company_codes');
        Schema::table('enrollments', fn (Blueprint $t) => $t->dropColumn('company_code'));
    }
};
