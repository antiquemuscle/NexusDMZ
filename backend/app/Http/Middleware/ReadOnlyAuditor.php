<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** An auditor admin reads everything and changes nothing, except signing out and their own password. */
class ReadOnlyAuditor
{
    public function handle(Request $request, Closure $next): Response
    {
        if ($request->user()?->isAuditor() && ! $request->isMethodSafe() && ! $request->routeIs('admin.logout', 'admin.password.change')) {
            abort(403, 'Auditor accounts are read-only.');
        }

        return $next($request);
    }
}
