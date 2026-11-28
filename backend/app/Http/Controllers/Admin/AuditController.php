<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;

class AuditController
{
    public function index()
    {
        return view('admin.audit', ['entries' => AuditEntry::orderByDesc('id')->paginate(50)]);
    }
}
