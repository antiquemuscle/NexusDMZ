<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\Console;
use App\Models\Export;
use App\Models\RecordView;
use App\Models\School;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Oversight (user, 2026-12-08): the auditor and regulator view. Everything the
 * DMZ holds, by source school, plus who can see what and who looked at or
 * released what. Read-only for everyone.
 */
class OversightController
{
    public function index()
    {
        $bySchool = School::orderBy('name')->get()->map(fn (School $s) => [
            'school' => $s,
            'students' => DB::table('school_students')->where('school_id', $s->id)->count(),
            'enrollments' => DB::table('enrollments')->where('school_id', $s->id)->count(),
            'completed' => DB::table('enrollments')->where('school_id', $s->id)->where('status', 'completed')->count(),
            'answers' => DB::table('answers')->where('school_id', $s->id)->count(),
            'questions' => DB::table('questions')->where('school_id', $s->id)->count(),
            'events' => DB::table('events')->where('school_id', $s->id)->count(),
        ]);

        $admins = User::orderBy('role')->orderBy('email')->get(['id', 'name', 'email', 'role', 'created_at']);
        $consoles = Console::with(['scopes', 'keys' => fn ($k) => $k->whereNull('revoked_at')])->orderBy('name')->get();
        $schoolNames = School::pluck('name', 'id');
        $exports = Export::latest('id')->limit(15)->get();
        $views = RecordView::latest('id')->limit(25)->get();
        $purges = AuditEntry::where('action', 'person_purged')->latest('id')->limit(10)->get();
        $reports = ReportController::REPORTS;

        return view('admin.oversight', compact('bySchool', 'admins', 'consoles', 'schoolNames', 'exports', 'views', 'purges', 'reports'));
    }
}
