<?php

use App\Http\Middleware\ConfigureTransportTrust;
use App\Http\Middleware\EnforceProductionCsrf;
use App\Http\Middleware\EnsureApiUserIsActive;
use App\Http\Middleware\EnsureAuthenticationVersionIsCurrent;
use App\Http\Middleware\EnsureProductionSessionPolicy;
use App\Http\Middleware\EnsureUserHasSupportedRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\SecurityHeaders;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Foundation\Http\Middleware\PreventRequestForgery;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpFoundation\Response;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->remove(TrustProxies::class);
        $middleware->prepend(ConfigureTransportTrust::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->web(
            prepend: [EnsureProductionSessionPolicy::class],
            replace: [PreventRequestForgery::class => EnforceProductionCsrf::class],
        );

        $middleware->alias([
            'active' => EnsureUserIsActive::class,
            'supported.role' => EnsureUserHasSupportedRole::class,
            'api.active' => EnsureApiUserIsActive::class,
            'auth.version' => EnsureAuthenticationVersionIsCurrent::class,
            'abilities' => CheckAbilities::class,
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions): void {
        $exceptions->shouldRenderJsonWhen(
            fn (Request $request) => $request->is('api/*') || $request->expectsJson(),
        );

        $exceptions->respond(
            fn (Response $response) => app(SecurityHeaders::class)
                ->apply(request(), $response)
        );
    })->create();
