<?php

namespace App\Http\Controllers\Admin;

use App\Models\AuditEntry;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Password;
use Illuminate\Validation\ValidationException;

/**
 * Admins choose their own passwords (2026-12-06): from the one-use link
 * dmz:admin:invite prints, and later on My password. Nobody types a
 * password for someone else.
 */
class PasswordController
{
    private const RULES = ['required', 'string', 'min:12', 'max:255', 'confirmed'];

    private const MESSAGES = [
        'password.min' => 'Use at least 12 characters.',
        'password.confirmed' => 'The two passwords don’t match.',
    ];

    public function showSet(Request $request, string $token)
    {
        return view('admin.set-password', ['token' => $token, 'email' => (string) $request->query('email', ''), 'valid' => $this->invited($request->query('email'), $token) !== null]);
    }

    public function set(Request $request, string $token)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => self::RULES], self::MESSAGES);
        $user = $this->invited($data['email'], $token);
        if (! $user) {
            throw ValidationException::withMessages(['email' => 'This link has expired or was already used. Ask a NexusDMZ administrator for a new one.']);
        }
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        Password::broker()->deleteToken($user);
        Auth::login($user);
        $request->session()->regenerate();
        AuditEntry::record('admin_password_set', "admin {$user->email}", ['via' => 'invite link']);

        return redirect('/admin/schools')->with('status', 'Your password is set. You’re signed in.');
    }

    public function showChange()
    {
        return view('admin.password');
    }

    public function change(Request $request)
    {
        $data = $request->validate(['current_password' => ['required', 'string'], 'password' => self::RULES], self::MESSAGES);
        $user = $request->user();
        if (! Hash::check($data['current_password'], $user->password)) {
            throw ValidationException::withMessages(['current_password' => 'That isn’t your current password.']);
        }
        $user->forceFill(['password' => Hash::make($data['password'])])->save();
        // Other sign-ins with the old password end.
        Auth::logoutOtherDevices($data['password']);
        AuditEntry::record('admin_password_changed', "admin {$user->email}");

        return redirect('/admin/password')->with('status', 'Your password is changed.');
    }

    private function invited(?string $email, string $token): ?User
    {
        $user = $email ? User::where('email', strtolower(trim($email)))->first() : null;

        return $user && Password::broker()->tokenExists($user, $token) ? $user : null;
    }
}
