<?php

namespace App\Http\Middleware;

use App\Support\DmzKind;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Routes that exist on one kind of DMZ only: "instructor" (the instructor
 * DMZ) or "cluster" (the Sun and satellites). Elsewhere they are not found.
 */
class DmzKindOnly
{
    public function handle(Request $request, Closure $next, string $kind): Response
    {
        abort_unless(($kind === 'instructor') === DmzKind::isInstructor(), 404);

        return $next($request);
    }
}
