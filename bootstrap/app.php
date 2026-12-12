<?php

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
        $middleware->append(\App\Http\Middleware\NoStore::class);
        $middleware->append(\App\Http\Middleware\SecurityHeaders::class);
        $middleware->alias([
            'staff' => \App\Http\Middleware\StaffAuth::class,
            'staff.role' => \App\Http\Middleware\StaffRole::class,
        ]);
        $middleware->redirectGuestsTo(fn () => route('staff.login'));
        $middleware->validateCsrfTokens(except: ['payments/payflow/return']);   // Payflow's return (confirmed with Payflow)
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        // a card typed for Telgoo5's add_card is never kept in the session to refill a form
        $exceptions->dontFlash(['card_number', 'cvv', 'expiration_month', 'expiration_year', 'ACCT', 'CVV2', 'EXPDATE', 'password', 'password_confirmation', 'current_password']);
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );
    })->create();
