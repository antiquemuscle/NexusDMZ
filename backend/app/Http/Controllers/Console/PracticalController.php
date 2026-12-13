<?php

namespace App\Http\Controllers\Console;

use App\Models\PracticalRecordFile;
use App\Services\ConsoleAccess;
use App\Services\Relay\PracticalRecords;
use Illuminate\Database\Query\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

/**
 * Practical results for consoles (user, 2026-12-13; docs/api/console.md
 * "Practical results"): range and other practical results from the field
 * apps, as NexusLMS answered them, with their files (the TR-001 PDF) and
 * timeline. Seen as far as the console's scopes and the "as" user's rule
 * allow the enrollment they belong to.
 */
class PracticalController extends ConsoleController
{
    public function index(Request $request)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $q = $this->query($access)->where('practical_records.id', '>', $after)->orderBy('practical_records.id')->limit($limit + 1)
            ->when($request->query('school'), fn ($q, $uid) => $q->where('schools.uid', $uid))
            ->when($request->query('dmz_student_id'), fn ($q, $id) => $q->where('people.dmz_id', $id))
            ->when($request->query('lms_enrollment_id'), fn ($q, $id) => $q->where('practical_records.lms_enrollment_id', (int) $id))
            ->when($request->query('since'), fn ($q, $since) => $q->where('practical_records.updated_at', '>=', self::since($since)));
        $rows = $q->get();
        $files = PracticalRecordFile::whereIn('practical_record_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('practical_record_id');

        return $this->list($rows, $limit, fn ($r) => PracticalRecords::present($r, $files->get($r->id, []), false));
    }

    public function show(Request $request, string $resultId)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $r = $this->query($access)->where('practical_records.uid', $resultId)->first();
        if (! $r) {
            return $this->error('not_found', 404);
        }

        return $this->ok(['data' => PracticalRecords::present($r, PracticalRecordFile::where('practical_record_id', $r->id)->orderBy('id')->get(), true)]);
    }

    /** The file's bytes (the TR-001 PDF, a target photo, a signed release); every request is audited. */
    public function file(Request $request, string $resultId, string $fileId)
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $r = $this->query($access)->where('practical_records.uid', $resultId)->first();
        $f = $r ? PracticalRecordFile::where('practical_record_id', $r->id)->where('file_id', $fileId)->first() : null;
        if (! $f) {
            return $this->error('not_found', 404);
        }
        if (! $f->path || ! Storage::disk(PracticalRecords::DISK)->exists($f->path)) {
            return $this->error('file_not_here', 404, ['hint' => 'Too large to reach this DMZ; it is kept in NexusLMS with the student\'s documents.']);
        }
        PracticalRecords::fileServed($access->console->name, $f, $resultId);
        $name = preg_replace('/[^A-Za-z0-9._-]/', '_', $f->filename);

        return response(Storage::disk(PracticalRecords::DISK)->get($f->path), 200, [
            'Content-Type' => $f->content_type,
            'Content-Disposition' => "attachment; filename=\"{$name}\"",
            'X-Content-SHA256' => $f->sha256,
            'Cache-Control' => 'no-store',
        ]);
    }

    private function query(ConsoleAccess $access): Builder
    {
        $q = DB::table('practical_records')->join('schools', 'schools.id', '=', 'practical_records.school_id')
            ->join('enrollments', fn ($j) => $j->on('enrollments.school_id', '=', 'practical_records.school_id')->on('enrollments.lms_enrollment_id', '=', 'practical_records.lms_enrollment_id'))
            ->join('people', 'people.id', '=', 'enrollments.person_id')
            ->select('practical_records.*', 'schools.uid as school_uid', 'people.dmz_id');

        return $access->records($q, 'enrollments.school_id', 'enrollments.company_id', 'enrollments.person_id', 'enrollments.shared', 'enrollments.company_code');
    }

    private static function since(string $since): string
    {
        try {
            return Carbon::parse($since)->utc()->toDateTimeString();
        } catch (\Throwable) {
            return '1970-01-01 00:00:00';
        }
    }
}
