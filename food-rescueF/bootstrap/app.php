<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Request;
use App\Http\Middleware\EnsureDonorIsActive;
use App\Http\Middleware\EnsureTermsAccepted;
use App\Http\Middleware\RoleMiddleware;

$isAccountApi = fn (Request $request): bool => $request->is(
    'api/auth/me', 'api/auth/password', 'api/donor/organization', 'api/donor/organization/*',
    'api/admin/donors', 'api/admin/donors/*', 'api/donor/registration', 'api/donor/registration/*',
    'api/admin/users', 'api/admin/users/*',
    'api/admin/beneficiaries', 'api/admin/beneficiaries/*',
    'api/beneficiary/registration', 'api/beneficiary/registration/*',
);

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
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
