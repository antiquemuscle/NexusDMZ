<?php

namespace App\Http\Controllers\Admin;

use App\Models\PracticalEnrollment;
use Illuminate\Http\Request;

/** On the instructor DMZ: the practical enrollments the Sun has pushed (stage 2), read only. */
class PracticalController
{
    public function index(Request $request)
    {
        $q = trim((string) $request->query('q', ''));
        $rows = PracticalEnrollment::query()
            ->when($q !== '', fn ($w) => $w->where(fn ($w) => $w->where('code', 'ilike', "%{$q}%")
                ->orWhereRaw("student->>'last_name' ilike ?", ["%{$q}%"])->orWhereRaw("course->>'title' ilike ?", ["%{$q}%"])))
            ->orderByDesc('updated_at')->paginate(50)->withQueryString();

        return view('admin.practicals', ['rows' => $rows, 'q' => $q]);
    }

    public function show(PracticalEnrollment $practical)
    {
        return view('admin.practical', ['p' => $practical]);
    }
}
