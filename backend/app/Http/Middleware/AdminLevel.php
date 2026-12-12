<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Admin levels (user, 2026-12-10): each admin page needs a task of the
 * admin's level; a read-only level changes nothing (except signing out and
 * their own password). Levels and admins are managed on the Sun only.
 */
class AdminLevel
{
    /** The first part of the admin path => the task it needs (and the page it opens). */
    public const PAGES = [
        'dashboard' => ['', 'sun.overview'], 'oversight' => ['oversight', 'sun.overview'],
        'reports' => ['reports', 'sun.reports'], 'exports' => ['exports', 'sun.reports'],
        'schools' => ['schools', 'sun.schools'], 'consoles' => ['consoles', 'sun.consoles'], 'satellites' => ['satellites', 'sun.satellites'],
        'enrollments' => ['enrollments', 'sun.enrollments'], 'reviews' => ['reviews', 'sun.enrollments'], 'invitations' => ['invitations', 'sun.enrollments'],
        'companies' => ['companies', 'sun.companies'],
        'alerts' => ['alerts', 'sun.alerts'], 'people' => ['people', 'sun.students'],
        'audit' => ['audit', 'sun.audit'], 'levels' => ['levels', 'sun.levels'],
    ];

    /** Pages every signed-in admin may use. */
    private const OPEN = ['login', 'logout', 'password', 'set-password'];

    public static function taskFor(Request $request): ?string
    {
        $first = (string) $request->segment(2);
        if (in_array($first, self::OPEN, true)) {
            return null;
        }
        foreach (self::PAGES as [$path, $task]) {
            if ($path === $first) {
                return $task;
            }
        }

        return 'sun.levels'; // an admin page not listed here: the highest area until it is
    }

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();
        if ($user && ($task = self::taskFor($request)) !== null) {
            // Opening a page needs See on its area; any change needs Change (user, 2026-12-10).
            if (! $request->isMethodSafe()) {
                abort_unless($user->allows("{$task}.change"), 403, 'Your level can see this, not change it.');
            }
            if (! $user->allows($task)) {
                if ($request->segment(2) === null && ($first = self::firstPage($user))) {
                    return redirect()->route($first);
                }
                abort(403, 'Your level does not include this page.');
            }
        }

        return $next($request);
    }

    /** The first page the admin's level opens, for the sign-in landing. */
    public static function firstPage($user): ?string
    {
        foreach (self::PAGES as $route => [, $task]) {
            if ($user->allows($task) && Route::has('admin.'.$route)) {
                return 'admin.'.$route;
            }
        }

        return null;
    }
}
