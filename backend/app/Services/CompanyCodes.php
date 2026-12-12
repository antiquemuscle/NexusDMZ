<?php

namespace App\Services;

use App\Models\AuditEntry;
use App\Models\CompanyCode;
use Illuminate\Support\Facades\DB;

/**
 * Company codes (round 8, intent/32 decisions 116-119, user 2026-12-11):
 * the first 3 letters of an EAN designate the company. The Sun keeps
 * which company_id each code stands for, more than one code to a company
 * allowed, set by the DMZ administrator or a console allowed to link
 * companies. The link is at the Sun only: nothing goes to NexusLMS.
 */
class CompanyCodes
{
    public const PATTERN = '/^[A-Za-z]{3}$/';

    public static function normalize(string $code): ?string
    {
        $code = trim($code);

        return preg_match(self::PATTERN, $code) ? strtoupper($code) : null;
    }

    /** @return array{0: CompanyCode, 1: bool} the code, and whether it changed */
    public function set(string $code, string $companyId, string $by, ?string $console = null, ?string $note = null): array
    {
        return DB::transaction(function () use ($code, $companyId, $by, $console, $note) {
            $row = CompanyCode::where('code', $code)->lockForUpdate()->first();
            if ($row && $row->company_id === $companyId) {
                return [$row, false];
            }
            $before = $row?->company_id;
            $row ??= new CompanyCode(['code' => $code]);
            $row->fill(['company_id' => $companyId, 'note' => $note, 'set_by' => $by, 'console' => $console])->save();
            AuditEntry::record('company_code_set', "company code {$code}", ['code' => $code, 'company_id' => $companyId, 'was' => $before, 'note' => $note],
                $console ? "console {$console} for {$by}" : $by);

            return [$row, true];
        });
    }

    public function remove(CompanyCode $row, string $by, string $reason, ?string $console = null): void
    {
        DB::transaction(function () use ($row, $by, $reason, $console) {
            AuditEntry::record('company_code_removed', "company code {$row->code}", ['code' => $row->code, 'company_id' => $row->company_id, 'reason' => $reason],
                $console ? "console {$console} for {$by}" : $by);
            $row->delete();
        });
    }

    public static function data(CompanyCode $c): array
    {
        return [
            'code' => $c->code, 'company_id' => $c->company_id, 'note' => $c->note, 'set_by' => $c->set_by, 'console' => $c->console,
            'enrollments' => DB::table('enrollments')->where('company_code', $c->code)->count(),
            'updated_at' => $c->updated_at?->toIso8601ZuluString(),
        ];
    }
}
