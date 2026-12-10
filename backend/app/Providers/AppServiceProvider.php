<?php

namespace App\Providers;

use App\Http\Middleware\AdminLevel;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
use Illuminate\Support\Facades\View;
use Illuminate\Support\ServiceProvider;

class AppServiceProvider extends ServiceProvider
{
    /**
     * Register any application services.
     */
    public function register(): void
    {
        //
    }

    /**
     * Bootstrap any application services.
     */
    public function boot(): void
    {
        // Console reads: 600 a minute per console (docs/api/console.md), answered 429 with Retry-After.
        // $ro on every admin page: hide the forms an auditor (read-only) can't use.
        // $ro: the page's area is See only for this admin's level (change forms hidden).
        View::composer('admin.*', function ($view) {
            $task = AdminLevel::taskFor(request());
            $view->with('ro', auth()->check() && $task !== null && ! auth()->user()->allows("{$task}.change"));
        });
        RateLimiter::for('console', fn (Request $request) => Limit::perMinute(600)->by('console:'.($request->attributes->get('dmz_console')?->id ?? $request->ip())));
        // Enrollment platforms (round 3): per key, generous for polling, a ceiling against runaway loops.
        RateLimiter::for('enroll', fn (Request $request) => Limit::perMinute(300)->by('enroll:'.($request->attributes->get('dmz_platform_key')?->id ?? $request->ip())));
    }
}
