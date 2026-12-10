<?php

namespace App\Http\Controllers\Intake;

use App\Services\StudentRegistry;
use Illuminate\Http\Request;

/** POST /v1/students/register (intent/32 decision 21). */
class StudentController
{
    public function register(Request $request, StudentRegistry $registry)
    {
        $data = $request->validate([
            'format_version' => ['required', 'string'],
            'lms_user_id' => ['required', 'integer'],
            'first_name' => ['required', 'string', 'max:255'],
            'last_name' => ['required', 'string', 'max:255'],
            'email' => ['nullable', 'string', 'max:255'],
            'phones' => ['nullable', 'array', 'max:5'],
            'phones.*' => ['string', 'max:40'],
            // The login's linked account across conjoined schools (NexusLMS intent/34): the same person, never a duplicate.
            'account_link' => ['nullable', 'string', 'max:26', 'alpha_num'],
            // Its other logins at the conjoined schools.
            'linked_logins' => ['nullable', 'array', 'max:50'],
            'linked_logins.*.school_uid' => ['required', 'string', 'max:40'],
            'linked_logins.*.lms_user_id' => ['required', 'integer'],
        ]);

        return response()->json($registry->register($request->attributes->get('dmz_school'), $data));
    }
}
