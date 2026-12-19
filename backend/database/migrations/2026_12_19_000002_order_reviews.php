<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Order review (user, 2026-12-19): every order line either goes on to the
 * school or waits here for Command Center. A line the DMZ can't make right
 * (stage intake), or the school refused (stage school), is kept where the
 * order arrived, with its problems, until it is resubmitted, sent again by
 * its platform, or rejected with a reason.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('order_reviews', function (Blueprint $t) {
            $t->id();
            $t->string('uid', 30)->unique(); // rvw_<ulid>
            $t->foreignId('enrollment_request_id')->constrained()->cascadeOnDelete();
            $t->unsignedInteger('line_index');
            $t->foreignId('platform_id')->nullable()->constrained()->nullOnDelete();
            $t->foreignId('school_id')->nullable()->constrained()->nullOnDelete();
            $t->string('company_id', 64)->nullable();
            $t->string('company_code', 10)->nullable(); // from the EAN (round 8), for console scopes
            $t->string('order_id', 120);
            $t->string('email')->nullable(); // lower case, to match a platform's resend
            $t->string('stage', 10); // intake, school
            $t->jsonb('problems'); // [{code, message, key?}], never a value
            $t->jsonb('line'); // the line as received, without sensitive values, best guesses applied
            $t->jsonb('adjusted')->nullable(); // keys the DMZ reformatted
            $t->text('sensitive')->nullable(); // encrypted {key: value} still good; deleted when closed
            $t->jsonb('sensitive_keys')->nullable(); // {key: on_file|reenter}
            $t->string('status', 20)->default('open'); // open, resubmitted, superseded, rejected
            $t->string('resolved_by')->nullable();
            $t->text('resolution')->nullable();
            $t->timestamp('resolved_at')->nullable();
            $t->string('new_receipt', 40)->nullable();
            $t->timestamps();
            $t->unique(['enrollment_request_id', 'line_index']);
            $t->index(['status', 'school_id']);
            $t->index(['platform_id', 'email', 'status']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('order_reviews');
    }
};
