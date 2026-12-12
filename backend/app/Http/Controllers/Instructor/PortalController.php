<?php

namespace App\Http\Controllers\Instructor;

use App\Models\AuditEntry;
use App\Models\Instructor;
use App\Services\Field\InstructorSignIn;
use App\Services\Field\SignInRefused;
use App\Support\Totp;
use BaconQrCode\Renderer\Image\SvgImageBackEnd;
use BaconQrCode\Renderer\ImageRenderer;
use BaconQrCode\Renderer\RendererStyle\RendererStyle;
use BaconQrCode\Writer;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\ValidationException;

/**
 * The instructor DMZ's own pages for field instructors (stage 1): setting up
 * an account from the one-use link (password, then authenticator), signing
 * in with email, password and code, and the home page. The dashboard comes
 * in stage 5.
 */
class PortalController
{
    private const PASSWORD = ['required', 'string', 'min:12', 'max:255', 'confirmed'];

    public function showLogin()
    {
        return view('field.login');
    }

    public function login(Request $request, InstructorSignIn $signIn)
    {
        $data = $request->validate(['email' => ['required', 'email'], 'password' => ['required', 'string'], 'code' => ['required', 'string', 'max:12']]);
        try {
            $instructor = $signIn->attempt($data['email'], $data['password'], $data['code'], 'instructor pages');
        } catch (SignInRefused $e) {
            return back()->withErrors(['email' => $e->message()])->onlyInput('email');
        }
        Auth::guard('instructor')->login($instructor);
        $request->session()->regenerate();
        AuditEntry::record('instructor_signed_in', "instructor {$instructor->uid}", ['via' => 'instructor pages'], $instructor->email);

        return redirect()->intended('/instructor');
    }

    public function logout(Request $request)
    {
        if ($i = Auth::guard('instructor')->user()) {
            AuditEntry::record('instructor_signed_out', "instructor {$i->uid}", ['via' => 'instructor pages'], $i->email);
        }
        Auth::guard('instructor')->logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        return redirect('/instructor/login');
    }

    public function home()
    {
        return view('field.home', ['i' => Auth::guard('instructor')->user()]);
    }

    /** Step 1 of setup: choose a password. */
    public function showSetup(string $token)
    {
        $i = Instructor::findBySetupToken($token);

        return view('field.setup', ['token' => $token, 'i' => $i]);
    }

    public function setPassword(Request $request, string $token)
    {
        $i = $this->invited($token);
        $data = $request->validate(['password' => self::PASSWORD], ['password.min' => 'Use at least 12 characters.', 'password.confirmed' => 'The two passwords don’t match.']);
        $i->forceFill(['password' => $data['password']])->save();
        $request->session()->put("instructor_setup.{$i->id}", Totp::newSecret()); // kept only until the code is confirmed

        return redirect("/instructor/setup/{$token}/authenticator");
    }

    /** Step 2: scan the QR code and confirm a code from the app. */
    public function showAuthenticator(Request $request, string $token)
    {
        $i = $this->invited($token);
        $secret = $request->session()->get("instructor_setup.{$i->id}");
        if (! $secret || ! $i->password) {
            return redirect("/instructor/setup/{$token}");
        }
        $uri = Totp::uri($secret, $i->email, 'AeA instructor DMZ');
        $qr = (new Writer(new ImageRenderer(new RendererStyle(200, 1), new SvgImageBackEnd)))->writeString($uri);

        return view('field.authenticator', ['token' => $token, 'i' => $i, 'secret' => $secret, 'qr' => $qr]);
    }

    public function confirmAuthenticator(Request $request, string $token)
    {
        $i = $this->invited($token);
        $secret = $request->session()->get("instructor_setup.{$i->id}");
        $data = $request->validate(['code' => ['required', 'string', 'max:12']]);
        if (! $secret || ($step = Totp::verify($secret, $data['code'])) === null) {
            throw ValidationException::withMessages(['code' => 'That code doesn’t match. Check the time on your phone and try the newest code.']);
        }
        $i->forceFill(['totp_secret' => $secret, 'totp_confirmed_at' => now(), 'totp_last_step' => $step,
            'setup_token_hash' => null, 'setup_token_expires_at' => null, 'last_signed_in_at' => now()])->save();
        $request->session()->forget("instructor_setup.{$i->id}");
        Auth::guard('instructor')->login($i);
        $request->session()->regenerate();
        AuditEntry::record('instructor_set_up', "instructor {$i->uid}", [], $i->email);

        return redirect('/instructor')->with('status', 'Your account is set up. You’re signed in.');
    }

    private function invited(string $token): Instructor
    {
        $i = Instructor::findBySetupToken($token);
        if (! $i) {
            abort(410, 'This setup link has expired or was already used. Ask Operations for a new one.');
        }

        return $i;
    }
}
