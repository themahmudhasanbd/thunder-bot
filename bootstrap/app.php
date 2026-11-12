<?php

use Illuminate\Auth\AuthenticationException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->validateCsrfTokens(except: [
            'webhooks/messenger',
            // UddoktaPay authenticates via the RT-UDDOKTAPAY-API-KEY header
            // (hash_equals) + server-side re-verification — it cannot send a
            // Laravel CSRF token. Without this, every gateway delivery 419s.
            'webhooks/uddoktapay',
            'mcp',
        ]);
        // No `login` route exists: API guests get a null redirect (the
        // exception renderer below turns it into a JSON 401); web guests
        // go to the site root instead of a 500.
        $middleware->redirectGuestsTo(fn (Request $request) => $request->is('api/*') ? null : '/');
        $middleware->alias([
            'admin' => \App\Http\Middleware\EnsureAdmin::class,
            'client' => \App\Http\Middleware\EnsureClient::class,
            'mcp' => \App\Http\Middleware\EnsureMcpAccess::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // API clients must never get the web login redirect.
        $exceptions->render(function (AuthenticationException $e, Request $request) {
            if ($request->is('api/*') || $request->is('mcp') || $request->expectsJson()) {
                return response()->json(['message' => 'Unauthenticated.'], 401);
            }
        });
    })->create();
