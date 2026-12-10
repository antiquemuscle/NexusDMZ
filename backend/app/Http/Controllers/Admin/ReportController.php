<?php

namespace App\Http\Controllers\Admin;

use App\Models\Export;
use App\Models\School;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;

/**
 * Reports and exports (user, 2026-12-08): the DMZ manager (and auditors) pick a
 * report and filters, see it on screen, and export it as CSV. Every export is
 * recorded with its filters, row count and a SHA-256 of the file, so anyone can
 * later prove exactly what was released.
 */
class ReportController
{
    public const REPORTS = [
        'enrollments' => 'Enrollments',
        'completions' => 'Completions',
        'students' => 'Students',
        'questions' => 'Question statistics',
    ];

    private const PREVIEW = 100;

    public function index(Request $request)
    {
        $f = $this->filters($request);
        [$columns, $rows, $total] = $this->run($f, self::PREVIEW);
        $schools = School::orderBy('name')->get(['id', 'name']);
        $companies = DB::table('companies')->orderBy('name')->get(['company_id', 'name']);
        $statuses = DB::table('enrollments')->distinct()->orderBy('status')->pluck('status');
        $reports = self::REPORTS;

        return view('admin.reports', compact('f', 'columns', 'rows', 'total', 'schools', 'companies', 'statuses', 'reports'));
    }

    public function export(Request $request)
    {
        $f = $this->filters($request);
        [$columns, $rows] = $this->run($f, null);

        $out = fopen('php://temp', 'w+');
        fputcsv($out, $columns);
        foreach ($rows as $r) {
            fputcsv($out, array_map(fn ($v) => $this->safeCell($v), array_values($r)));
        }
        rewind($out);
        $csv = stream_get_contents($out);
        fclose($out);

        $user = $request->user();
        $export = Export::create([
            'user_id' => $user->id, 'actor' => $user->email, 'report' => $f['report'],
            'filters' => array_filter($f, fn ($v, $k) => $k !== 'report' && $v !== null && $v !== '', ARRAY_FILTER_USE_BOTH),
            'rows' => count($rows), 'sha256' => hash('sha256', $csv), 'ip' => $request->ip(), 'created_at' => now(),
        ]);

        $name = 'nexusdmz-'.$f['report'].'-'.now()->format('Ymd-His').'-'.$export->id.'.csv';

        return response($csv, 200, [
            'Content-Type' => 'text/csv; charset=UTF-8',
            'Content-Disposition' => 'attachment; filename="'.$name.'"',
            'X-NexusDMZ-Export' => (string) $export->id,
            'X-NexusDMZ-SHA256' => $export->sha256,
        ]);
    }

    /** The export record: every export, newest first. */
    public function exports()
    {
        $exports = Export::latest('id')->paginate(50);
        $reports = self::REPORTS;

        return view('admin.exports', compact('exports', 'reports'));
    }

    private function filters(Request $request): array
    {
        $d = $request->validate([
            'report' => ['nullable', 'in:'.implode(',', array_keys(self::REPORTS))],
            'school' => ['nullable', 'integer'],
            'company' => ['nullable', 'string', 'max:64'],
            'status' => ['nullable', 'string', 'max:30'],
            'from' => ['nullable', 'date'],
            'to' => ['nullable', 'date'],
            'course' => ['nullable', 'string', 'max:120'],
        ]);

        return [
            'report' => $d['report'] ?? 'enrollments',
            'school' => isset($d['school']) ? (int) $d['school'] : null,
            'company' => $d['company'] ?? null,
            'status' => $d['status'] ?? null,
            'from' => $d['from'] ?? null,
            'to' => $d['to'] ?? null,
            'course' => $d['course'] ?? null,
        ];
    }

    /** @return array{0: list<string>, 1: list<array>, 2: int} columns, rows (up to $limit), total rows */
    private function run(array $f, ?int $limit): array
    {
        return match ($f['report']) {
            'questions' => $this->questions($f, $limit),
            'students' => $this->students($f, $limit),
            default => $this->enrollments($f, $limit, $f['report'] === 'completions'),
        };
    }

    private function enrollments(array $f, ?int $limit, bool $completions): array
    {
        $q = DB::table('enrollments as e')->join('schools as s', 's.id', '=', 'e.school_id')->join('people as p', 'p.id', '=', 'e.person_id')
            ->leftJoin('companies as c', 'c.company_id', '=', 'e.company_id');
        $this->scope($q, $f, 'e');
        if ($completions) {
            $q->where('e.status', 'completed');
        } elseif ($f['status']) {
            $q->where('e.status', $f['status']);
        }
        $dateCol = $completions ? 'e.status_at' : 'e.enrolled_at';
        if ($f['from']) {
            $q->where($dateCol, '>=', Carbon::parse($f['from'])->startOfDay());
        }
        if ($f['to']) {
            $q->where($dateCol, '<=', Carbon::parse($f['to'])->endOfDay());
        }
        if ($f['course']) {
            $q->where(fn ($w) => $w->where('e.course_title', 'ilike', '%'.$f['course'].'%')->orWhere('e.course_code', 'ilike', '%'.$f['course'].'%'));
        }
        $total = (clone $q)->count();
        $q->orderByDesc($dateCol)->orderBy('e.id');
        if ($limit) {
            $q->limit($limit);
        }
        $rows = $q->get([
            'p.dmz_id', 'p.first_name', 'p.last_name', 's.name as school', 'e.course_code', 'e.course_title',
            DB::raw("coalesce(c.name, e.company_id, 'RETAIL') as company"), 'e.status', 'e.final_score',
            'e.enrolled_at', 'e.status_at', 'e.expires_at',
        ])->map(fn ($r) => (array) $r)->all();
        $columns = ['DMZ ID', 'First name', 'Last name', 'School', 'Course code', 'Course', 'Company', 'Status', 'Score', 'Enrolled', $completions ? 'Completed' : 'Status changed', 'Expires'];

        return [$columns, $rows, $total];
    }

    private function students(array $f, ?int $limit): array
    {
        $q = DB::table('school_students as ss')->join('schools as s', 's.id', '=', 'ss.school_id')->join('people as p', 'p.id', '=', 'ss.person_id');
        if ($f['school']) {
            $q->where('ss.school_id', $f['school']);
        }
        if ($f['company']) {
            $q->whereExists(fn ($w) => $w->from('enrollments as e')->whereColumn('e.person_id', 'ss.person_id')->whereColumn('e.school_id', 'ss.school_id')->where('e.company_id', $f['company']));
        }
        if ($f['from']) {
            $q->where('ss.created_at', '>=', Carbon::parse($f['from'])->startOfDay());
        }
        if ($f['to']) {
            $q->where('ss.created_at', '<=', Carbon::parse($f['to'])->endOfDay());
        }
        $total = (clone $q)->count();
        $q->orderBy('p.last_name')->orderBy('p.first_name');
        if ($limit) {
            $q->limit($limit);
        }
        $rows = $q->get([
            'p.dmz_id', 'p.first_name', 'p.last_name', 's.name as school', 'ss.lms_user_id', 'ss.match',
            DB::raw("case when ss.possible_duplicate_at is null then '' else coalesce(ss.duplicate_resolution, 'open') end as duplicate"),
            DB::raw('(select count(*) from enrollments e where e.person_id = ss.person_id and e.school_id = ss.school_id) as enrollments'),
            DB::raw("(select count(*) from enrollments e where e.person_id = ss.person_id and e.school_id = ss.school_id and e.status = 'completed') as completed"),
            'ss.created_at as registered',
        ])->map(fn ($r) => (array) $r)->all();

        return [['DMZ ID', 'First name', 'Last name', 'School', 'NexusLMS user', 'Matched as', 'Possible duplicate', 'Enrollments', 'Completed', 'Registered'], $rows, $total];
    }

    /** Per question serial: attempts, correct and time; practice is counted apart from graded work. */
    private function questions(array $f, ?int $limit): array
    {
        $q = DB::table('answers as a')->join('schools as s', 's.id', '=', 'a.school_id');
        if ($f['school']) {
            $q->where('a.school_id', $f['school']);
        }
        if ($f['company']) {
            $q->whereExists(fn ($w) => $w->from('enrollments as e')->whereColumn('e.lms_enrollment_id', 'a.lms_enrollment_id')->whereColumn('e.school_id', 'a.school_id')->where('e.company_id', $f['company']));
        }
        if ($f['from']) {
            $q->where('a.answered_at', '>=', Carbon::parse($f['from'])->startOfDay());
        }
        if ($f['to']) {
            $q->where('a.answered_at', '<=', Carbon::parse($f['to'])->endOfDay());
        }
        $q->groupBy('s.name', 'a.serial', 'a.version', 'a.kind');
        $total = DB::query()->fromSub((clone $q)->select('a.serial'), 'x')->count();
        $q->orderBy('s.name')->orderBy('a.serial')->orderBy('a.version')->orderBy('a.kind');
        if ($limit) {
            $q->limit($limit);
        }
        $rows = $q->get([
            's.name as school', 'a.serial', 'a.version', 'a.kind',
            DB::raw('count(*) as attempts'), DB::raw('sum(case when a.correct then 1 else 0 end) as correct'),
            DB::raw('round(100.0 * avg(case when a.correct then 1 else 0 end), 1) as pct_correct'),
            DB::raw('round(avg(a.seconds)) as avg_seconds'),
        ])->map(fn ($r) => (array) $r)->all();

        return [['School', 'Serial', 'Version', 'Kind', 'Attempts', 'Correct', '% correct', 'Avg seconds'], $rows, $total];
    }

    private function scope($q, array $f, string $alias): void
    {
        if ($f['school']) {
            $q->where("{$alias}.school_id", $f['school']);
        }
        if (in_array($f['company'], ['retail', 'independent'], true)) {
            $q->where(fn ($w) => $w->whereNull("{$alias}.company_id")->orWhere("{$alias}.company_id", Catalogs::RETAIL));
        } elseif ($f['company']) {
            $q->where("{$alias}.company_id", $f['company']);
        }
    }

    /** A cell that starts like a formula is quoted, so a spreadsheet never runs it. */
    private function safeCell($v): string
    {
        $v = (string) $v;

        return $v !== '' && str_contains('=+-@', $v[0]) && ! is_numeric($v) ? "'".$v : $v;
    }
}
