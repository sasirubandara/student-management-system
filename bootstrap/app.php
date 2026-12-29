<?php

use App\Console\GuardedQueueWorkCommand;
use App\Console\GuardedScheduleRunCommand;
use App\Exceptions\ConfidentialExceptionHandler;
use App\Http\Middleware\ConfigureTransportTrust;
use App\Http\Middleware\EnsureApiUserIsActive;
use App\Http\Middleware\EnsureAuthenticationVersionIsCurrent;
use App\Http\Middleware\EnsureProductionSessionPolicy;
use App\Http\Middleware\EnsureUserHasSupportedRole;
use App\Http\Middleware\EnsureUserIsActive;
use App\Http\Middleware\MeasureOperationalRequest;
use App\Http\Middleware\SecurityHeaders;
use App\Logging\ConfidentialLogManager;
use App\Logging\ProductionDiagnosticFallback;
use App\Services\ProductionExceptionResponse;
use Illuminate\Contracts\Debug\ExceptionHandler;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;
use Illuminate\Http\Middleware\TrustProxies;
use Illuminate\Http\Request;
use Laravel\Sanctum\Http\Middleware\CheckAbilities;
use Symfony\Component\HttpFoundation\Response;

$app = Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withCommands([GuardedQueueWorkCommand::class, GuardedScheduleRunCommand::class])
    ->withMiddleware(function (Middleware $middleware): void {
        $middleware->remove(TrustProxies::class);
        $middleware->prepend(ConfigureTransportTrust::class);
        $middleware->append(MeasureOperationalRequest::class);
        $middleware->append(SecurityHeaders::class);
        $middleware->web(prepend: [EnsureProductionSessionPolicy::class]);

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
            fn (Request $request) => app(ProductionExceptionResponse::class)->expectsJson($request),
        );

        $exceptions->render(
            fn (Throwable $exception, Request $request) => app(ProductionExceptionResponse::class)
                ->render($exception, $request)
        );

        $exceptions->respond(function (Response $response, Throwable $exception, Request $request): Response {
            $response = app(ProductionExceptionResponse::class)->finalize($response, $exception, $request);

            return app(SecurityHeaders::class)->apply($request, $response);
        });
    })->create();

$app->singleton(ExceptionHandler::class, ConfidentialExceptionHandler::class);
$app->singleton(ProductionDiagnosticFallback::class);
$app->singleton('log', fn ($app) => new ConfidentialLogManager($app));

return $app;
