<?php

namespace App\Providers;

use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\RateLimiter;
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
        RateLimiter::for('console', fn (Request $request) => Limit::perMinute(600)->by('console:'.($request->attributes->get('dmz_console')?->id ?? $request->ip())));
    }
}
