<?php

namespace App\Http\Controllers\Intake;

use App\Models\Company;

/** GET /v1/companies: the company list NexusLMS caches (intent/32 decision 34). */
class CompanyController
{
    public function index()
    {
        return response()->json(['companies' => Company::orderBy('name')->get(['company_id', 'name'])]);
    }
}
