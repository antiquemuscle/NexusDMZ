<?php

use App\Http\Middleware\AdminLevel;
use App\Http\Middleware\DmzKindOnly;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        apiPrefix: 'v1',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('instructor', 'instructor/*') ? '/instructor/login' : '/admin/login');
        $middleware->alias(['admin.level' => AdminLevel::class, 'dmz.kind' => DmzKindOnly::class]);
        // Behind the server's HTTPS front and the stack's nginx (deploy/): their
        // X-Forwarded-* headers give the real scheme and client address. Only
        // private addresses are proxies, so a client can't fake its own IP in
        // X-Forwarded-For (the sign-in throttle counts by IP).
        $middleware->trustProxies(at: ['127.0.0.1', '10.0.0.0/8', '172.16.0.0/12', '192.168.0.0/16']);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('v1/*') || $request->expectsJson(),
        );
    })->create();
