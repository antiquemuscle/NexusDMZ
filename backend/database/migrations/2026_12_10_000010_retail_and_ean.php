<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * RETAIL replaces INDEPENDENT (user, 2026-12-10; NexusLMS intent/34
 * decisions 10-11): stored values renamed; the EAN kept on each enrollment
 * (null = RETAIL).
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::table('enrollments', function (Blueprint $t) {
            $t->string('ean', 32)->nullable()->index();
        });
        foreach (['enrollments', 'feed', 'groups', 'invitations', 'reports', 'companies', 'company_links', 'permissions', 'console_scopes'] as $table) {
            if (Schema::hasColumn($table, 'company_id')) {
                DB::table($table)->where('company_id', 'INDEPENDENT')->update(['company_id' => 'RETAIL']);
            }
        }
        // Order lines kept as JSON (enrollment requests and their copies at the Sun).
        foreach (['enrollment_requests' => 'lines', 'inbound_requests' => 'lines'] as $table => $col) {
            if (Schema::hasColumn($table, $col)) {
                DB::statement("update {$table} set {$col} = replace({$col}::text, '\"company_id\": \"INDEPENDENT\"', '\"company_id\": \"RETAIL\"')::jsonb where {$col}::text like '%\"INDEPENDENT\"%'");
                DB::statement("update {$table} set {$col} = replace({$col}::text, '\"company_id\":\"INDEPENDENT\"', '\"company_id\":\"RETAIL\"')::jsonb where {$col}::text like '%\"INDEPENDENT\"%'");
            }
        }
    }

    public function down(): void
    {
        Schema::table('enrollments', fn (Blueprint $t) => $t->dropColumn('ean'));
    }
};
