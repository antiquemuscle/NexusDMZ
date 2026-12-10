<?php

namespace App\Http\Controllers\Console;

use App\Models\Report;
use App\Services\ConsoleAccess;
use App\Services\Enroll\Reports;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

/**
 * Reports for consoles on a satellite (round 3 stage 7, decisions 69,
 * 73-75): only for students in the console's scope, and only for a named
 * console user ("as") whose access rule allows reports. Notes and
 * resolutions are recorded here and handed to the Sun on its next push.
 */
class ReportController extends ConsoleController
{
    private function reportAccess(Request $request): ConsoleAccess|JsonResponse
    {
        $access = $this->access($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        if (! $access->rule) {
            return $this->error('as_required', 403, ['message' => 'Name the console user (as) whose access rule allows reports.']);
        }
        if (! $access->rule->allows('console.reports')) {
            return $this->error('reports_not_allowed', 403, ['user' => $access->rule->user]);
        }

        return $access;
    }

    private function query(ConsoleAccess $access)
    {
        $q = DB::table('reports')->leftJoin('people', 'people.dmz_id', '=', 'reports.dmz_id')->select('reports.id');

        return $access->records($q, 'reports.school_id', 'reports.company_id', 'people.id');
    }

    public function index(Request $request)
    {
        $access = $this->reportAccess($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        [$after, $limit] = $this->page($request);
        $status = in_array($request->query('status'), ['open', 'resolved'], true) ? $request->query('status') : null;
        $ids = $this->query($access)->where('reports.id', '>', $after)
            ->when($status, fn ($q) => $q->where('reports.status', $status))
            ->orderBy('reports.id')->limit($limit + 1)->pluck('reports.id');
        $rows = Report::with(['school', 'events'])->whereIn('id', $ids)->orderBy('id')->get();

        return $this->list($rows, $limit, fn (Report $r) => Reports::data($r));
    }

    private function find(ConsoleAccess $access, string $uid): ?Report
    {
        $id = $this->query($access)->where('reports.uid', $uid)->value('reports.id');

        return $id ? Report::with(['school', 'events'])->find($id) : null;
    }

    public function show(Request $request, string $uid, Reports $reports)
    {
        $access = $this->reportAccess($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $report = $this->find($access, $uid);
        if (! $report) {
            return $this->error('not_found', 404);
        }
        $reports->event($report, 'viewed', $access->rule->user, null, sent: false);

        return $this->ok(['data' => Reports::data($report->fresh(['school', 'events']))]);
    }

    public function note(Request $request, string $uid, Reports $reports)
    {
        return $this->step($request, $uid, $reports, 'noted', 'note');
    }

    public function resolve(Request $request, string $uid, Reports $reports)
    {
        return $this->step($request, $uid, $reports, 'resolved', 'reason');
    }

    private function step(Request $request, string $uid, Reports $reports, string $action, string $field)
    {
        $access = $this->reportAccess($request);
        if (! $access instanceof ConsoleAccess) {
            return $access;
        }
        $text = trim((string) $request->input($field));
        if ($text === '') {
            return $this->error('invalid', 422, ['message' => $action === 'resolved' ? 'Resolving needs a reason: why the value is different or why it was changed.' : 'A note needs text.']);
        }
        $report = $this->find($access, $uid);
        if (! $report) {
            return $this->error('not_found', 404);
        }
        if ($action === 'resolved' && $report->status === 'resolved') {
            return $this->error('already_resolved', 409);
        }
        $reports->event($report, $action, $access->rule->user, mb_substr($text, 0, 5000), sent: false);

        return $this->ok(['data' => Reports::data($report->fresh(['school', 'events']))]);
    }
}
