<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use App\Http\Middleware\EnsureDonorIsActive;
use App\Http\Middleware\EnsureTermsAccepted;
use App\Http\Middleware\RoleMiddleware;

$isAccountApi = fn (Request $request): bool => $request->is('api/*');

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withBroadcasting(
        __DIR__.'/../routes/channels.php',
        ['prefix' => 'api', 'middleware' => ['api', 'auth:sanctum', 'donor.active']],
    )
    ->withMiddleware(function (Middleware $middleware) use ($isAccountApi) {
        $middleware->statefulApi();
        $middleware->validateCsrfTokens(except: ['api/*']);
        $middleware->redirectGuestsTo(fn (Request $request) => $isAccountApi($request) ? null : route('login'));
        $middleware->alias([
            'role' => RoleMiddleware::class,
            'terms.accepted' => EnsureTermsAccepted::class,
            'donor.active' => EnsureDonorIsActive::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) use ($isAccountApi) {
        $exceptions->shouldRenderJsonWhen(fn (Request $request) => $isAccountApi($request) || $request->expectsJson());
    })->create();
