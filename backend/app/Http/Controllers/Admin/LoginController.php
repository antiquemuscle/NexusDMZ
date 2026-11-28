<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;

class LoginController
{
    public function show()
    {
        return view('admin.login');
    }

    public function login(Request $request)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string']]);
        if (! Auth::attempt(['email' => strtolower($data['email']), 'password' => $data['password']])) {
            AuditEntry::record('admin_sign_in_failed', null, ['email' => strtolower($data['email'])], 'sign-in page');

            return back()->withErrors(['email' => 'That email and password don’t match.'])->onlyInput('email');
        }
        $request->session()->regenerate();
        AuditEntry::record('admin_signed_in');

        return redirect()->intended('/admin/schools');
    }

    public function logout(Request $request)
    {
        AuditEntry::record('admin_signed_out');
        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/admin/login');
    }
}
